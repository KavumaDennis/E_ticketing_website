<?php

namespace App\Http\Resources;

use App\Models\Post;
use App\Models\PostComment;

/**
 * Transforms a Post into the JSON shape consumed by the mobile app
 * (see akavaako-app/src/types/post.ts ApiPost / ApiPostComment).
 */
class PostResource
{
    public static function comment(?PostComment $comment, ?\App\Models\User $viewer = null): ?array
    {
        if (! $comment) {
            return null;
        }

        return [
            'id' => $comment->id,
            'user' => UserResource::public($comment->relationLoaded('user') ? $comment->user : $comment->user()->first()),
            'comment' => $comment->comment,
            'created_at' => optional($comment->created_at)->toIso8601String(),
        ];
    }

    public static function comments(iterable $comments, ?\App\Models\User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($comment) => static::comment($comment, $viewer),
            is_array($comments) ? $comments : iterator_to_array($comments)
        )));
    }

    public static function tree(iterable $comments, ?\App\Models\User $viewer = null): array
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

    public static function one(?Post $post, ?\App\Models\User $viewer = null): ?array
    {
        if (! $post) {
            return null;
        }

        $media = $post->relationLoaded('media') ? $post->media : $post->media()->get();

        $mediaArray = array_values(array_map(function ($item) {
            return [
                'id' => $item->id,
                'url' => asset('storage/'.ltrim($item->path, '/')),
                'type' => $item->type,
                'order' => (int) $item->order,
            ];
        }, $media->all()));

        $event = $post->relationLoaded('event') ? $post->event : $post->event()->first();

        return [
            'id' => $post->id,
            'user' => UserResource::public($post->relationLoaded('user') ? $post->user : $post->user()->first()),
            'event_id' => $post->event_id ? (int) $post->event_id : null,
            'event' => $event ? ['id' => $event->id, 'event_name' => $event->event_name] : null,
            'caption' => $post->caption,
            'privacy' => $post->privacy,
            'is_recap' => (bool) $post->is_recap,
            'verified_attendance' => (bool) ($post->verified_attendance ?? false),
            'hashtags' => $post->relationLoaded('hashtags')
                ? $post->hashtags->pluck('tag')->values()->all()
                : $post->hashtags()->pluck('tag')->all(),
            'media' => $mediaArray,
            'likes_count' => (int) $post->likes()->count(),
            'comments_count' => (int) $post->comments()->count(),
            'reposts_count' => (int) $post->reposts()->active()->count(),
            'is_liked' => (bool) ($viewer ? $post->isLikedBy($viewer) : false),
            'is_reposted' => (bool) ($viewer ? $post->isRepostedBy($viewer) : false),
            'published_at' => optional($post->published_at)->toIso8601String(),
            'expires_at' => optional($post->expires_at)->toIso8601String(),
            'created_at' => optional($post->created_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $posts, ?\App\Models\User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($post) => static::one($post, $viewer),
            is_array($posts) ? $posts : iterator_to_array($posts)
        )));
    }
}
