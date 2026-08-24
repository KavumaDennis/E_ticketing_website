<?php

namespace App\Http\Resources;

use App\Models\Trend;
use App\Models\TrendComment;

class TrendResource
{
    public static function comment(?TrendComment $comment, ?\App\Models\User $viewer = null): ?array
    {
        if (! $comment) {
            return null;
        }

        return [
            'id' => $comment->id,
            'trend_id' => $comment->trend_id,
            'parent_id' => $comment->parent_id ? (int) $comment->parent_id : null,
            'user' => UserResource::one($comment->relationLoaded('user') ? $comment->user : $comment->user()->first()),
            'comment' => $comment->comment,
            'likes_count' => (int) $comment->likes()->count(),
            'is_liked' => (bool) ($viewer ? $comment->isLikedBy($viewer) : false),
            'replies_count' => (int) $comment->replies()->count(),
            'created_at' => optional($comment->created_at)->toIso8601String(),
        ];
    }

    public static function comments(iterable $comments, ?\App\Models\User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($comment) => static::comment($comment, $viewer),
            iterator_to_array($comments)
        )));
    }

    public static function one(?Trend $trend, ?\App\Models\User $viewer = null): ?array
    {
        if (! $trend) {
            return null;
        }

        $media = $trend->relationLoaded('media')
            ? $trend->media
            : $trend->media()->get();

        $mediaArray = array_values(array_map(function ($item) {
            return [
                'id' => $item->id,
                'url' => asset('storage/'.ltrim($item->path, '/')),
                'type' => $item->type,
                'order' => (int) $item->order,
            ];
        }, $media->all()));

        return [
            'id' => $trend->id,
            'user' => UserResource::one($trend->relationLoaded('user') ? $trend->user : $trend->user()->first()),
            'event' => $trend->event_id ? $trend->event : null,
            'title' => $trend->title,
            'body' => $trend->body,
            'image' => $trend->getFirstMediaUrlAttribute(),
            'media' => $mediaArray,
            'location' => $trend->location,
            'interest_tags' => $trend->interest_tags ?: [],
            'likes_count' => (int) $trend->likes()->count(),
            'comments_count' => (int) $trend->comments()->count(),
            'is_liked' => (bool) ($viewer ? $trend->isLikedBy($viewer) : false),
            'is_sponsored' => (bool) $trend->is_sponsored,
            'is_boosted' => (bool) ((int) $trend->boost_level > 0),
            'is_editors_pick' => (bool) $trend->is_editors_pick,
            'created_at' => optional($trend->created_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $trends, ?\App\Models\User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($trend) => static::one($trend, $viewer),
            iterator_to_array($trends)
        )));
    }

    public static function tree(iterable $comments, ?\App\Models\User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($comment) => tap(static::comment($comment, $viewer), function (&$node) use ($comment, $viewer) {
                if ($node) {
                    $node['replies'] = static::comments($comment->relationLoaded('replies') ? $comment->replies : [], $viewer);
                }
            }),
            iterator_to_array($comments)
        )));
    }
}