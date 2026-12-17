<?php

namespace App\Http\Resources;

use App\Models\Memory;
use App\Models\MemoryComment;
use App\Models\TicketPurchase;
use App\Models\User;

/**
 * Canonical JSON shape for a durable Memory (see akavaako-app/src/types/memory.ts).
 */
class MemoryResource
{
    /** @var array<int, int> */
    private static array $eventAttendeeTotals = [];

    public static function one(?Memory $memory, ?User $viewer = null): ?array
    {
        if (! $memory) {
            return null;
        }

        $media = $memory->relationLoaded('media') ? $memory->media : $memory->media()->get();
        $event = $memory->relationLoaded('event') ? $memory->event : $memory->event()->first();
        $postcards = $memory->relationLoaded('postcards') ? $memory->postcards : $memory->postcards()->get();
        $owner = $memory->relationLoaded('user') ? $memory->user : $memory->user()->first();

        $mediaArray = array_values(array_map(fn ($item) => [
            'id' => $item->id,
            'url' => asset('storage/'.ltrim($item->path, '/')),
            'type' => $item->type,
            'order' => (int) $item->order,
            'from_postcard' => $item->postcard_media_id !== null,
        ], $media->all()));

        // Views count
        $viewsCount = 0;
        if (array_key_exists('views_count', $memory->getAttributes())) {
            $viewsCount = (int) $memory->getAttribute('views_count');
        } elseif (Memory::hasViewsTable()) {
            $viewsCount = (int) $memory->views()->count();
        }

        // Likes & Comments (fail-open if social tables are not migrated yet)
        $likesCount = 0;
        $isLiked = false;
        if (Memory::hasLikesTable()) {
            if (array_key_exists('likes_count', $memory->getAttributes())) {
                $likesCount = (int) $memory->getAttribute('likes_count');
            } else {
                $likesCount = (int) $memory->likes()->count();
            }
            if ($viewer) {
                if ($memory->relationLoaded('likes')) {
                    $isLiked = $memory->likes->contains(fn ($l) => (int) $l->user_id === (int) $viewer->id);
                } else {
                    $isLiked = $memory->likes()->where('user_id', $viewer->id)->exists();
                }
            }
        }

        $commentsCount = 0;
        if (Memory::hasCommentsTable()) {
            if (array_key_exists('comments_count', $memory->getAttributes())) {
                $commentsCount = (int) $memory->getAttribute('comments_count');
            } else {
                $commentsCount = (int) $memory->comments()->count();
            }
        }

        // Squad Collaborators
        $collaboratorUsers = [];
        $isCollaborator = false;
        if (Memory::hasCollaboratorsTable()) {
            $collabs = $memory->relationLoaded('collaborators')
                ? $memory->collaborators
                : $memory->collaborators()->get();

            foreach ($collabs as $cUser) {
                $collaboratorUsers[] = UserResource::public($cUser);
                if ($viewer && (int) $cUser->id === (int) $viewer->id) {
                    $isCollaborator = true;
                }
            }
        }

        // Stamped Event Passport Stub (verified ticket proof when memory is linked to an event)
        $passportStamp = null;
        if ($event) {
            $eventId = (int) $event->id;
            if (! array_key_exists($eventId, self::$eventAttendeeTotals)) {
                self::$eventAttendeeTotals[$eventId] = (int) TicketPurchase::where('event_id', $eventId)
                    ->where('status', 'paid')
                    ->where('quantity', '>', 0)
                    ->distinct('user_id')
                    ->count('user_id');
            }
            $totalAttendees = self::$eventAttendeeTotals[$eventId];

            $purchase = $owner
                ? TicketPurchase::where('event_id', $eventId)
                    ->where('user_id', $owner->id)
                    ->where('status', 'paid')
                    ->where('quantity', '>', 0)
                    ->orderBy('paid_at')
                    ->orderBy('id')
                    ->first()
                : null;

            $attendeeNumber = null;
            if ($purchase) {
                $earlier = (int) TicketPurchase::where('event_id', $eventId)
                    ->where('status', 'paid')
                    ->where('quantity', '>', 0)
                    ->where('id', '<=', $purchase->id)
                    ->distinct('user_id')
                    ->count('user_id');
                $attendeeNumber = max(1, $earlier);
            }

            $passportStamp = [
                'verified' => $purchase !== null,
                'ticket_tier' => $purchase ? strtoupper((string) ($purchase->ticket_type ?: 'REGULAR')) : null,
                'venue' => $event->venue ?: ($event->location ?: null),
                'event_date' => optional($event->event_date)->format('Y-m-d'),
                'attendee_number' => $attendeeNumber,
                'total_attendees' => max($totalAttendees, $purchase ? 1 : 0),
            ];
        }

        return [
            'id' => $memory->id,
            'user' => UserResource::public($owner),
            'intent' => $memory->intent,
            'title' => $memory->title,
            'note' => $memory->note,
            'privacy' => $memory->privacy,
            'is_pinned' => Memory::hasPinnedColumn() ? (bool) $memory->is_pinned : false,
            'memory_date' => optional($memory->memory_date)->format('Y-m-d'),
            'event_id' => $memory->event_id ? (int) $memory->event_id : null,
            'event' => $event ? [
                'id' => $event->id,
                'event_name' => $event->event_name,
                'venue' => $event->venue,
                'location' => $event->location,
            ] : null,
            'passport_stamp' => $passportStamp,
            'collaborators' => array_values(array_filter($collaboratorUsers)),
            'is_collaborator' => $isCollaborator,
            'media' => $mediaArray,
            'postcards' => PostcardResource::many($postcards, $viewer),
            'postcards_count' => count($postcards),
            'views_count' => $viewsCount,
            'likes_count' => $likesCount,
            'is_liked' => $isLiked,
            'comments_count' => $commentsCount,
            'created_at' => optional($memory->created_at)->toIso8601String(),
            'updated_at' => optional($memory->updated_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $memories, ?User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($memory) => static::one($memory, $viewer),
            is_array($memories) ? $memories : iterator_to_array($memories)
        )));
    }

    public static function commentTree(iterable $comments): array
    {
        $items = is_array($comments) ? $comments : iterator_to_array($comments);

        return array_values(array_map(fn (MemoryComment $c) => self::formatComment($c), $items));
    }

    public static function formatComment(MemoryComment $comment): array
    {
        $replies = $comment->relationLoaded('replies')
            ? $comment->replies->map(fn (MemoryComment $r) => self::formatComment($r))->values()->all()
            : [];

        return [
            'id' => (int) $comment->id,
            'memory_id' => (int) $comment->memory_id,
            'parent_id' => $comment->parent_id ? (int) $comment->parent_id : null,
            'comment' => $comment->comment,
            'user' => UserResource::public(
                $comment->relationLoaded('user') ? $comment->user : $comment->user()->first()
            ),
            'replies' => $replies,
            'created_at' => optional($comment->created_at)->toIso8601String(),
        ];
    }
}
