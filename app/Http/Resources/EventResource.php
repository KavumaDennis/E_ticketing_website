<?php

namespace App\Http\Resources;

use App\Models\Event;
use App\Models\EventWishlistItem;

class EventResource
{
    /**
     * Serialize a single event. The $viewer is used only to add viewer-specific
     * booleans (is_liked / is_saved / is_wishlisted) when provided; it is never leaked to JSON.
     */
    public static function one(?Event $event, ?\App\Models\User $viewer = null, bool $includeWishlistItem = true): ?array
    {
        if (! $event) {
            return null;
        }

        $media = $event->relationLoaded('media')
            ? $event->media
            : $event->media()->get();

        $mediaArray = array_values(array_map(function ($item) {
            return [
                'id' => $item->id,
                'url' => asset('storage/'.ltrim($item->path, '/')),
                'is_video' => (bool) $item->getIsVideoAttribute(),
                'order' => (int) $item->order,
            ];
        }, $media->all()));

        return [
            'id' => $event->id,
            'event_name' => $event->event_name,
            'category' => $event->category,
            'organizer' => OrganizerResource::summary($event->relationLoaded('organizer') ? $event->organizer : $event->organizer()->first()),
            'location' => $event->location,
            'venue' => $event->venue,
            'latitude' => $event->latitude !== null ? (float) $event->latitude : null,
            'longitude' => $event->longitude !== null ? (float) $event->longitude : null,
            'city' => $event->city,
            'country' => $event->country,
            'event_date' => optional($event->event_date)->toDateString(),
            'start_time' => $event->start_time,
            'end_time' => $event->end_time,
            'description' => $event->description,
            'ticket_instructions' => $event->ticket_instructions,
            'image' => $event->getFirstMediaUrlAttribute(),
            'media' => $mediaArray,
            'tickets' => collect(['regular', 'vip', 'vvip'])->mapWithKeys(function (string $tier) use ($event) {
                $configured = $event->isTierConfigured($tier);
                $remaining = $configured ? $event->remainingTicketsForTier($tier, true) : 0;

                return [
                    $tier => [
                        'price' => (int) ($event->{$tier.'_price'} ?? 0),
                        'quantity' => (int) ($event->{$tier.'_quantity'} ?? 0),
                        'configured' => $configured,
                        'remaining' => $remaining,
                        'is_sold_out' => $configured && $remaining !== null && $remaining <= 0,
                    ],
                ];
            })->all(),
            'likes_count' => (int) ($event->likes_count ?? $event->likes()->count()),
            'comments_count' => (int) ($event->comments_count ?? $event->comments()->count()),
            'shares_count' => (int) ($event->shares_count ?? $event->shares()->count()),
            'saves_count' => (int) ($event->saves_count ?? $event->savedBy()->count()),
            'is_liked' => (bool) ($viewer ? $event->isLikedBy($viewer) : false),
            'is_saved' => (bool) ($viewer ? $event->isSavedBy($viewer) : false),
            'is_shared' => (bool) ($viewer ? $event->isSharedBy($viewer) : false),
            'is_waitlisted' => (bool) ($viewer ? $event->isWaitlistedBy($viewer) : false),
            'is_wishlisted' => (bool) ($viewer ? self::viewerWishItem($event, $viewer) !== null : false),
            'viewer_wishlist_item' => ($viewer && $includeWishlistItem && ($wItem = self::viewerWishItem($event, $viewer)))
                ? WishlistItemResource::one($wItem, $viewer)
                : null,
            'is_boosted' => (bool) $event->isBoostActive(),
            'is_hot' => (bool) $event->isHot(),
            'is_sold_out' => (bool) $event->isSoldOut(),
            'is_upcoming' => (bool) $event->isUpcoming(),
            'friends_going_count' => (int) ($event->getAttribute('friends_going_count') ?? 0),
            'feed_reason' => $event->getAttribute('feed_reason'),
            'created_at' => optional($event->created_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $events, ?\App\Models\User $viewer = null): array
    {
        $list = iterator_to_array($events);
        if ($viewer && ! empty($list)) {
            $eventIds = array_values(array_filter(array_map(fn ($e) => $e?->id, $list)));
            $wishMap = ! empty($eventIds)
                ? EventWishlistItem::where('user_id', $viewer->id)
                    ->whereIn('event_id', $eventIds)
                    ->with(['pool.contributions'])
                    ->get()
                    ->keyBy('event_id')
                : collect();
            foreach ($list as $ev) {
                if ($ev instanceof Event) {
                    $ev->setAttribute('_preloaded_viewer_wish', $wishMap->get($ev->id) ?: false);
                }
            }
        }

        return array_values(array_filter(array_map(
            fn ($event) => static::one($event, $viewer, false),
            $list
        )));
    }

    private static function viewerWishItem(Event $event, \App\Models\User $viewer): ?EventWishlistItem
    {
        $preloaded = $event->getAttribute('_preloaded_viewer_wish');
        if ($preloaded === false) {
            return null;
        }
        if ($preloaded instanceof EventWishlistItem) {
            return $preloaded;
        }

        return EventWishlistItem::where('user_id', $viewer->id)
            ->where('event_id', $event->id)
            ->with(['pool.contributions'])
            ->first();
    }

    public static function summaryOnly(?Event $event): ?array
    {
        if (! $event) {
            return null;
        }

        return [
            'id' => $event->id,
            'event_name' => $event->event_name,
            'category' => $event->category,
            'location' => $event->location,
            'venue' => $event->venue,
            'latitude' => $event->latitude !== null ? (float) $event->latitude : null,
            'longitude' => $event->longitude !== null ? (float) $event->longitude : null,
            'city' => $event->city,
            'country' => $event->country,
            'event_date' => optional($event->event_date)->toDateString(),
            'start_time' => $event->start_time,
            'image' => $event->getFirstMediaUrlAttribute(),
            'organizer' => $event->organizer?->business_name,
        ];
    }
}