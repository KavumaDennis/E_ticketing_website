<?php

namespace App\Http\Resources;

use App\Models\PulseMoment;
use App\Models\PulseMomentComment;
use App\Models\User;
use Illuminate\Support\Facades\URL;

class PulseMomentResource
{
    public static function one(?PulseMoment $moment, ?User $viewer = null, bool $useSignedMedia = false): ?array
    {
        if (! $moment) {
            return null;
        }

        $reactions = $moment->relationLoaded('reactions')
            ? $moment->reactions
            : $moment->reactions()->get();

        $grouped = $reactions->groupBy('reaction')->map(fn ($items, $key) => [
            'reaction' => (string) $key,
            'count' => $items->count(),
            'reacted' => (bool) ($viewer && $items->contains(fn ($r) => (int) $r->user_id === (int) $viewer->id)),
        ])->values()->all();

        $isLiked = (bool) ($viewer && $reactions->contains(fn ($r) => (int) $r->user_id === (int) $viewer->id && $r->reaction === 'heart'));
        $creator = $moment->relationLoaded('user') ? $moment->user : $moment->user()->first();
        $event = $moment->relationLoaded('event') ? $moment->event : null;

        $mediaUrl = $useSignedMedia
            ? URL::temporarySignedRoute(
                'api.v1.pulse.moments.media',
                now()->addMinutes((int) config('pulse.moments.signed_media_ttl_minutes', 180)),
                ['moment' => $moment->id, 'viewer' => $viewer?->id ?? 0]
            )
            : asset('storage/'.ltrim($moment->media_path, '/'));

        $thumbnailUrl = $moment->thumbnail_path
            ? asset('storage/'.ltrim($moment->thumbnail_path, '/'))
            : null;

        return [
            'id' => (int) $moment->id,
            'uuid' => (string) $moment->uuid,
            'event_id' => (int) $moment->event_id,
            'event' => $event ? EventResource::summaryOnly($event) : null,
            'user' => UserResource::public($creator),
            'media_type' => (string) $moment->media_type,
            'media_url' => $mediaUrl,
            'thumbnail_url' => $thumbnailUrl,
            'mime_type' => (string) $moment->mime_type,
            'file_size' => (int) $moment->file_size,
            'width' => $moment->width ? (int) $moment->width : null,
            'height' => $moment->height ? (int) $moment->height : null,
            'duration_seconds' => $moment->duration_seconds !== null ? (int) $moment->duration_seconds : null,
            'caption' => $moment->caption,
            'is_sensitive' => (bool) $moment->is_sensitive,
            'moderation_status' => (string) $moment->moderation_status,
            'promoted_to_trend_id' => $moment->promoted_to_trend_id ? (int) $moment->promoted_to_trend_id : null,
            'likes_count' => (int) $moment->likes_count,
            'reactions_count' => (int) $moment->reactions_count,
            'comments_count' => (int) $moment->comments_count,
            'shares_count' => (int) $moment->shares_count,
            'views_count' => (int) $moment->views_count,
            'is_liked' => $isLiked,
            'reactions' => $grouped,
            'is_owner' => (bool) ($viewer && (int) $moment->user_id === (int) $viewer->id),
            'created_at' => optional($moment->created_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $moments, ?User $viewer = null, bool $useSignedMedia = false): array
    {
        return array_values(array_filter(array_map(
            fn ($moment) => static::one($moment, $viewer, $useSignedMedia),
            iterator_to_array($moments)
        )));
    }

    public static function comment(PulseMomentComment $comment, ?User $viewer = null): array
    {
        $author = $comment->relationLoaded('user') ? $comment->user : $comment->user()->first();

        return [
            'id' => (int) $comment->id,
            'moment_id' => (int) $comment->moment_id,
            'user' => UserResource::public($author),
            'body' => (string) $comment->body,
            'is_owner' => (bool) ($viewer && (int) $comment->user_id === (int) $viewer->id),
            'created_at' => optional($comment->created_at)->toIso8601String(),
        ];
    }
}
