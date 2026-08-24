<?php

namespace App\Http\Resources;

use App\Models\Message;

class MessageResource
{
    public static function one(?Message $message, ?\App\Models\User $viewer = null): ?array
    {
        if (! $message) {
            return null;
        }

        $attachments = $message->relationLoaded('attachments')
            ? $message->attachments
            : $message->attachments()->get();

        $reactions = [];
        if ($message->relationLoaded('reactions')) {
            $reactions = $message->reactions
                ->groupBy('emoji')
                ->map(fn ($items, $emoji) => [
                    'emoji' => (string) $emoji,
                    'count' => $items->count(),
                    'reacted' => (bool) ($viewer && $items->contains(fn ($r) => (int) $r->user_id === (int) $viewer->id)),
                ])->values()->all();
        }

        $readBy = $message->relationLoaded('reads')
            ? $message->reads->pluck('user_id')->all()
            : $message->reads()->pluck('user_id')->all();

        return [
            'id' => $message->id,
            'conversation_id' => $message->conversation_id,
            'sender' => UserResource::one($message->relationLoaded('sender') ? $message->sender : $message->sender()->first()),
            'body' => $message->body,
            'type' => $message->type,
            'attachments' => array_values(array_map(function ($attachment) {
                return [
                    'id' => $attachment->id,
                    'type' => $attachment->type,
                    'size' => $attachment->size,
                    'url' => asset('storage/'.ltrim($attachment->path, '/')),
                ];
            }, $attachments->all())),
            'reactions' => $reactions,
            'read_by' => $readBy,
            'created_at' => optional($message->created_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $messages, ?\App\Models\User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($message) => static::one($message, $viewer),
            iterator_to_array($messages)
        )));
    }
}