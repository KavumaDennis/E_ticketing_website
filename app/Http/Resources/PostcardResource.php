<?php

namespace App\Http\Resources;

use App\Models\Postcard;
use App\Models\PostcardComment;
use App\Models\User;

/**
 * Canonical JSON shape for Postcard (see akavaako-app/src/types/post.ts).
 */
class PostcardResource
{
    public static function comment(?PostcardComment $comment, ?User $viewer = null): ?array
    {
        if (! $comment) {
            return null;
        }

        return [
            'id' => $comment->id,
            'postcard_id' => $comment->postcard_id,
            'parent_id' => $comment->parent_id ? (int) $comment->parent_id : null,
            'user' => UserResource::public($comment->relationLoaded('user') ? $comment->user : $comment->user()->first()),
            'comment' => $comment->comment,
            'likes_count' => (int) $comment->likes()->count(),
            'is_liked' => $comment->isLikedBy($viewer),
            'replies_count' => (int) $comment->replies()->count(),
            'created_at' => optional($comment->created_at)->toIso8601String(),
        ];
    }

    public static function comments(iterable $comments, ?User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($comment) => static::comment($comment, $viewer),
            is_array($comments) ? $comments : iterator_to_array($comments)
        )));
    }

    public static function tree(iterable $comments, ?User $viewer = null): array
    {
        $items = is_array($comments) ? $comments : iterator_to_array($comments);

        return array_values(array_filter(array_map(function ($comment) use ($viewer) {
            $node = static::comment($comment, $viewer);
            if ($node) {
                $node['replies'] = static::comments(
                    $comment->relationLoaded('replies') ? $comment->replies : [],
                    $viewer
                );
            }

            return $node;
        }, $items)));
    }

    public static function one(?Postcard $postcard, ?User $viewer = null): ?array
    {
        if (! $postcard) {
            return null;
        }

        $media = $postcard->relationLoaded('media') ? $postcard->media : $postcard->media()->get();

        $mediaArray = array_values(array_map(function ($item) {
            return [
                'id' => $item->id,
                'url' => asset('storage/'.ltrim($item->path, '/')),
                'type' => $item->type,
                'order' => (int) $item->order,
            ];
        }, $media->all()));

        $event = $postcard->relationLoaded('event') ? $postcard->event : $postcard->event()->first();
        $place = $postcard->relationLoaded('place') ? $postcard->place : $postcard->place()->first();

        return [
            'id' => $postcard->id,
            'kind' => $postcard->kind,
            'user' => UserResource::public($postcard->relationLoaded('user') ? $postcard->user : $postcard->user()->first()),
            'event_id' => $postcard->event_id ? (int) $postcard->event_id : null,
            'event' => $event ? ['id' => $event->id, 'event_name' => $event->event_name] : null,
            'place_id' => $postcard->place_id ? (int) $postcard->place_id : null,
            'place' => $place ? ['id' => $place->id, 'name' => $place->name, 'area' => $place->area] : null,
            'caption' => $postcard->caption,
            'privacy' => $postcard->privacy,
            'is_recap' => (bool) $postcard->is_recap,
            'verified_attendance' => (bool) $postcard->verified_attendance,
            'hashtags' => $postcard->relationLoaded('hashtags')
                ? $postcard->hashtags->pluck('tag')->values()->all()
                : $postcard->hashtags()->pluck('tag')->all(),
            'media' => $mediaArray,
            'likes_count' => (int) ($postcard->getAttribute('likes_count') ?? $postcard->likes()->count()),
            'comments_count' => (int) ($postcard->getAttribute('comments_count') ?? $postcard->comments()->count()),
            'reposts_count' => (int) ($postcard->getAttribute('reposts_count') ?? $postcard->reposts()->active()->count()),
            'views_count' => (int) ($postcard->getAttribute('views_count') ?? $postcard->views()->count()),
            'is_liked' => (bool) ($viewer ? $postcard->isLikedBy($viewer) : false),
            'is_reposted' => (bool) ($viewer ? $postcard->isRepostedBy($viewer) : false),
            'is_viewed' => (bool) ($viewer ? $postcard->isViewedBy($viewer) : false),
            'feed_reason' => $postcard->getAttribute('feed_reason'),
            'published_at' => optional($postcard->published_at)->toIso8601String(),
            'expires_at' => optional($postcard->expires_at)->toIso8601String(),
            'created_at' => optional($postcard->created_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $postcards, ?User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($postcard) => static::one($postcard, $viewer),
            is_array($postcards) ? $postcards : iterator_to_array($postcards)
        )));
    }
}
