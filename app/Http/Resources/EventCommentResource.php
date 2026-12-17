<?php

namespace App\Http\Resources;

use App\Models\EventComment;

class EventCommentResource
{
    public static function one(?EventComment $comment, ?\App\Models\User $viewer = null): ?array
    {
        if (! $comment) {
            return null;
        }

        return [
            'id' => $comment->id,
            'event_id' => $comment->event_id,
            'parent_id' => $comment->parent_id ? (int) $comment->parent_id : null,
            'user' => UserResource::one($comment->relationLoaded('user') ? $comment->user : $comment->user()->first()),
            'comment' => $comment->comment,
            'likes_count' => $comment->relationLoaded('likes')
                ? $comment->likes->count()
                : (int) $comment->likes()->count(),
            'is_liked' => (bool) ($viewer && ($comment->relationLoaded('likes')
                ? $comment->likes->contains('user_id', $viewer->id)
                : $comment->likes()->where('user_id', $viewer->id)->exists())),
            'replies_count' => $comment->relationLoaded('replies')
                ? $comment->replies->count()
                : (int) $comment->replies()->count(),
            'created_at' => optional($comment->created_at)->toIso8601String(),
        ];
    }

    /**
     * Build a nested tree (root comments with replies).
     */
    public static function tree(iterable $comments, ?\App\Models\User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($comment) => tap(static::one($comment, $viewer), function (&$item) use ($comment, $viewer) {
                if ($item) {
                    $item['replies'] = static::many($comment->relationLoaded('replies') ? $comment->replies : [], $viewer);
                }
            }),
            iterator_to_array($comments)
        )));
    }

    public static function many(iterable $comments, ?\App\Models\User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($comment) => static::one($comment, $viewer),
            iterator_to_array($comments)
        )));
    }
}