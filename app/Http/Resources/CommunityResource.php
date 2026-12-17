<?php

namespace App\Http\Resources;

use App\Models\ConversationParticipant;
use App\Models\EventCommunity;
use App\Models\User;
use App\Services\EventCommunityService;
use App\Support\EventStaff;

/**
 * Serializes an event community for the mobile client.
 *
 * Membership decides how much of the card is filled in: a non-member who is
 * eligible sees the event, the size of the room and why they can join, but not
 * the latest message — community content belongs to its members.
 */
class CommunityResource
{
    /**
     * @param  array{participant?: ?ConversationParticipant, member_count?: int, unread_count?: int, eligible?: bool, resolve_refusal?: bool}  $options
     */
    public static function one(EventCommunity $community, ?User $viewer = null, array $options = []): array
    {
        $event = $community->relationLoaded('event') ? $community->event : $community->event()->first();

        if ($event !== null) {
            $community->setRelation('event', $event);
        }

        $participant = array_key_exists('participant', $options)
            ? $options['participant']
            : ($viewer !== null ? EventCommunityService::participant($community, $viewer) : null);

        $isMember = $participant !== null && $participant->deleted_at === null && $participant->banned_at === null;
        $isOrganizer = $event !== null && $viewer !== null && EventStaff::canManage($event, $viewer);
        $isManager = $isOrganizer || ($isMember && $participant->role === 'admin');
        $eligible = $options['eligible'] ?? null;

        if ($eligible === null && $viewer !== null && $event !== null) {
            $eligible = $isOrganizer || EventCommunityService::paidTicketType($viewer, $event) !== null;
        }

        $canJoin = ! $isMember && ($eligible ?? false) && $community->is_enabled && $community->isWithinAccessWindow();
        $joinRefusal = null;

        if (! $isMember && ! empty($options['resolve_refusal']) && $viewer !== null) {
            $joinRefusal = EventCommunityService::joinRefusal($community, $viewer);
        }

        $sendRefusal = null;
        $canSend = $isMember || $isManager;

        if (! $canSend) {
            $sendRefusal = 'Join the community to take part.';
        } elseif ($community->isReadOnly()) {
            $canSend = false;
            $sendRefusal = 'This community is read-only now that the event has ended.';
        } elseif ($community->announcement_only && ! $isManager) {
            $canSend = false;
            $sendRefusal = 'Only the organiser can post in this community right now.';
        }

        $latestMessage = null;

        if ($isMember || $isManager) {
            $conversation = $community->relationLoaded('conversation')
                ? $community->conversation
                : $community->conversation()->first();

            if ($conversation !== null) {
                $latestMessage = MessageResource::one(
                    $conversation->relationLoaded('lastMessage')
                        ? $conversation->lastMessage
                        : $conversation->lastMessage()->first(),
                    $viewer
                );
            }
        }

        return [
            'id' => $community->id,
            'conversation_id' => $community->conversation_id,
            'name' => $community->name(),
            'event' => EventResource::summaryOnly($event),
            'status' => $community->status(),
            'is_enabled' => (bool) $community->is_enabled,
            'announcement_only' => (bool) $community->announcement_only,
            'is_member' => $isMember,
            'is_organizer' => $isOrganizer,
            'is_manager' => $isManager,
            'role' => $participant?->role,
            'can_join' => $canJoin,
            'join_refusal' => $joinRefusal,
            'member_count' => (int) ($options['member_count'] ?? EventCommunityService::memberCount($community)),
            'unread_count' => (int) ($options['unread_count'] ?? 0),
            'muted' => $participant !== null && $participant->muted_until !== null && $participant->muted_until->isFuture(),
            'muted_until' => optional($participant?->muted_until)->toIso8601String(),
            'joined_at' => optional($participant?->joined_at)->toIso8601String(),
            'latest_message' => $latestMessage,
            'open_at' => optional($community->open_at)->toIso8601String(),
            'close_at' => optional($community->close_at)->toIso8601String(),
            'archived_at' => optional($community->archived_at)->toIso8601String(),
            'eligible_ticket_types' => $community->eligible_ticket_types,
            'permissions' => [
                'can_send' => $canSend,
                'send_refusal' => $sendRefusal,
                'can_moderate' => $isManager,
                'can_manage_settings' => $isOrganizer,
                'can_announce' => $isManager && ! $community->isReadOnly(),
            ],
            'created_at' => optional($community->created_at)->toIso8601String(),
        ];
    }
}
