<?php

namespace App\Http\Resources;

use App\Models\PulseStream;
use App\Models\PulseStreamComment;
use App\Models\User;

class PulseStreamResource
{
    public static function one(?PulseStream $stream, ?User $viewer = null): ?array
    {
        if (! $stream) {
            return null;
        }

        $broadcaster = $stream->relationLoaded('user') ? $stream->user : $stream->user()->first();
        $event = $stream->relationLoaded('event') ? $stream->event : null;

        return [
            'id' => (int) $stream->id,
            'uuid' => (string) $stream->uuid,
            'event_id' => (int) $stream->event_id,
            'event' => $event ? EventResource::summaryOnly($event) : null,
            'broadcaster' => UserResource::public($broadcaster),
            'title' => $stream->title,
            'description' => $stream->description,
            'status' => (string) $stream->status,
            'is_live' => $stream->isLive(),
            'provider' => (string) $stream->provider,
            'room_name' => (string) $stream->provider_room_name,
            'playback_url' => $stream->playback_url,
            'replay_url' => $stream->allow_replay ? $stream->replay_url : null,
            'thumbnail_url' => $stream->thumbnail_url,
            'allow_replay' => (bool) $stream->allow_replay,
            'is_sensitive' => (bool) $stream->is_sensitive,
            'moderation_status' => (string) $stream->moderation_status,
            'viewer_count' => (int) $stream->viewer_count,
            'peak_viewer_count' => (int) $stream->peak_viewer_count,
            'reactions_count' => (int) $stream->reactions_count,
            'comments_count' => (int) $stream->comments_count,
            'shares_count' => (int) $stream->shares_count,
            'duration_seconds' => $stream->durationSeconds(),
            'started_at' => optional($stream->started_at)->toIso8601String(),
            'ended_at' => optional($stream->ended_at)->toIso8601String(),
            'is_owner' => (bool) ($viewer && (int) $stream->user_id === (int) $viewer->id),
            'metadata' => $stream->metadata ?? [],
            'created_at' => optional($stream->created_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $streams, ?User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($stream) => static::one($stream, $viewer),
            iterator_to_array($streams)
        )));
    }

    public static function comment(PulseStreamComment $comment, ?User $viewer = null): array
    {
        $author = $comment->relationLoaded('user') ? $comment->user : $comment->user()->first();

        return [
            'id' => (int) $comment->id,
            'stream_id' => (int) $comment->stream_id,
            'event_id' => (int) $comment->event_id,
            'user' => UserResource::public($author),
            'body' => (string) $comment->body,
            'is_owner' => (bool) ($viewer && (int) $comment->user_id === (int) $viewer->id),
            'created_at' => optional($comment->created_at)->toIso8601String(),
        ];
    }
}
