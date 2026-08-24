<?php

namespace App\Http\Resources;

use App\Models\Event;

class EventResource
{
    /**
     * Serialize a single event. The $viewer is used only to add viewer-specific
     * booleans (is_liked / is_saved) when provided; it is never leaked to JSON.
     */
    public static function one(?Event $event, ?\App\Models\User $viewer = null): ?array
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
            'event_date' => optional($event->event_date)->toDateString(),
            'start_time' => $event->start_time,
            'end_time' => $event->end_time,
            'description' => $event->description,
            'ticket_instructions' => $event->ticket_instructions,
            'image' => $event->getFirstMediaUrlAttribute(),
            'media' => $mediaArray,
            'tickets' => [
                'regular' => ['price' => (int) $event->regular_price, 'quantity' => (int) $event->regular_quantity],
                'vip' => ['price' => (int) $event->vip_price, 'quantity' => (int) $event->vip_quantity],
                'vvip' => ['price' => (int) $event->vvip_price, 'quantity' => (int) $event->vvip_quantity],
            ],
            'likes_count' => (int) $event->likes()->count(),
            'comments_count' => (int) $event->comments()->count(),
            'is_liked' => (bool) ($viewer ? $event->isLikedBy($viewer) : false),
            'is_saved' => (bool) ($viewer ? $event->isSavedBy($viewer) : false),
            'is_boosted' => (bool) $event->isBoostActive(),
            'is_hot' => (bool) $event->isHot(),
            'is_sold_out' => (bool) $event->isSoldOut(),
            'is_upcoming' => (bool) $event->isUpcoming(),
            'created_at' => optional($event->created_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $events, ?\App\Models\User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($event) => static::one($event, $viewer),
            iterator_to_array($events)
        )));
    }

    public static function summaryOnly(?Event $event): ?array
    {
        if (! $event) {
            return null;
        }

        return [
            'id' => $event->id,
            'event_name' => $event->event_name,
            'location' => $event->location,
            'venue' => $event->venue,
            'event_date' => optional($event->event_date)->toDateString(),
            'image' => $event->getFirstMediaUrlAttribute(),
        ];
    }
}