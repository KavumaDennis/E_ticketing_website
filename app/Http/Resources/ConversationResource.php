<?php

namespace App\Http\Resources;

use App\Models\Conversation;

class ConversationResource
{
    public static function one(Conversation $conversation, ?\App\Models\User $viewer = null): array
    {
        $participants = $conversation->relationLoaded('participants')
            ? $conversation->participants
            : $conversation->participants()->get();

        $otherUsers = $participants
            ->reject(fn ($p) => $viewer && $p->user_id === $viewer->id)
            ->map(fn ($p) => $p->relationLoaded('user') ? $p->user : $p->user()->first())
            ->values();

        return [
            'id' => $conversation->id,
            'is_group' => (bool) $conversation->is_group,
            'name' => $conversation->name,
            'is_community' => $conversation->isCommunity(),
            'community_id' => $conversation->relationLoaded('community')
                ? optional($conversation->community)->id
                : null,
            'event' => $conversation->event_id ? EventResource::summaryOnly($conversation->event) : null,
            'participants' => UserResource::many($otherUsers),
            'last_message' => $conversation->relationLoaded('lastMessage')
                ? MessageResource::one($conversation->lastMessage, $viewer)
                : ($conversation->lastMessage()->first() ? MessageResource::one($conversation->lastMessage()->first(), $viewer) : null),
            'created_at' => optional($conversation->created_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $conversations, ?\App\Models\User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($conversation) => static::one($conversation, $viewer),
            iterator_to_array($conversations)
        )));
    }
}