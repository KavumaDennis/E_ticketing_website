<?php

namespace App\Http\Resources;

use App\Models\ConversationParticipant;
use App\Models\EventCommunity;
use App\Models\User;

class CommunityMemberResource
{
    public static function one(ConversationParticipant $participant, EventCommunity $community, ?User $viewer = null): ?array
    {
        $user = $participant->relationLoaded('user') ? $participant->user : $participant->user()->first();

        if ($user === null) {
            return null;
        }

        $organizerId = $community->event?->organizer?->user_id;

        return [
            'user' => UserResource::public($user),
            'role' => $participant->role,
            'is_organizer' => $organizerId !== null && (int) $organizerId === (int) $user->id,
            'is_manager' => $participant->role === 'admin',
            'is_banned' => $participant->banned_at !== null,
            'ban_reason' => $viewer !== null && $viewer->id === $user->id ? $participant->ban_reason : null,
            'joined_at' => optional($participant->joined_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $participants, EventCommunity $community, ?User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($participant) => static::one($participant, $community, $viewer),
            iterator_to_array($participants)
        )));
    }
}
