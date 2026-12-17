<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Event;
use App\Models\EventCommunity;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Support\EventStaff;
use Illuminate\Support\Facades\DB;

/**
 * Community lifecycle and permissions.
 *
 * The community *is* the event's group conversation; this service only decides
 * who may be in it and what they may do. Ticket ownership makes someone
 * eligible, joining stays voluntary, and every rule is enforced here so the
 * mobile client cannot talk its way past the check.
 */
class EventCommunityService
{
    /**
     * Make sure the community and its conversation exist. Called when an event is
     * created, when an organiser opens community settings, and on first access.
     * The organiser is seeded as an admin but buyers are never added.
     */
    public static function ensureForEvent(Event $event, ?User $creator = null): EventCommunity
    {
        return DB::transaction(function () use ($event, $creator) {
            $conversation = Conversation::firstOrCreate(
                ['event_id' => $event->id, 'is_group' => true, 'match_id' => null],
                ['name' => $event->event_name.' Community']
            );

            $community = EventCommunity::firstOrCreate(
                ['event_id' => $event->id],
                [
                    'conversation_id' => $conversation->id,
                    'is_enabled' => true,
                    'created_by' => $creator?->id ?? EventStaff::organizerFor($event)?->user_id,
                ]
            );

            // An older event group may predate the community table.
            if ($community->conversation_id === null) {
                $community->conversation_id = $conversation->id;
                $community->save();
            }

            $organizerUserId = EventStaff::organizerFor($event)?->user_id;

            if ($organizerUserId !== null) {
                $conversation->participants()->updateOrCreate(
                    ['user_id' => $organizerUserId],
                    [
                        'role' => 'admin',
                        'joined_at' => now(),
                        'deleted_at' => null,
                        'banned_at' => null,
                        'ban_reason' => null,
                    ]
                );
            }

            return $community->fresh(['event', 'conversation']);
        });
    }

    public static function forEvent(Event $event): ?EventCommunity
    {
        return EventCommunity::where('event_id', $event->id)->first();
    }

    /** The paid ticket tier this user currently holds for the event, if any. */
    public static function paidTicketType(User $user, Event $event): ?string
    {
        $type = TicketPurchase::where('user_id', $user->id)
            ->where('event_id', $event->id)
            ->where('status', 'paid')
            ->where('quantity', '>', 0)
            ->orderByDesc('paid_at')
            ->value('ticket_type');

        return $type === null ? null : (string) $type;
    }

    public static function isOrganizer(EventCommunity $community, User $user): bool
    {
        $event = $community->event;

        return $event !== null && EventStaff::canManage($event, $user);
    }

    /** Organiser staff and anyone the organiser promoted inside the thread. */
    public static function isManager(EventCommunity $community, User $user): bool
    {
        if (static::isOrganizer($community, $user)) {
            return true;
        }

        $participant = static::participant($community, $user);

        return $participant !== null && $participant->role === 'admin';
    }

    public static function participant(EventCommunity $community, User $user): ?ConversationParticipant
    {
        if ($community->conversation_id === null) {
            return null;
        }

        return ConversationParticipant::where('conversation_id', $community->conversation_id)
            ->where('user_id', $user->id)
            ->first();
    }

    public static function isMember(EventCommunity $community, User $user): bool
    {
        $member = static::participant($community, $user);

        return $member !== null && $member->deleted_at === null && $member->banned_at === null;
    }

    /**
     * Why membership is refused, or null when it is allowed.
     * The checks are ordered so the client can say something useful.
     */
    public static function joinRefusal(EventCommunity $community, User $user): ?string
    {
        if (! $community->is_enabled) {
            return 'The organiser has turned this community off.';
        }

        if (static::isOrganizer($community, $user)) {
            return null;
        }

        $participant = static::participant($community, $user);

        if ($participant !== null && $participant->banned_at !== null) {
            return 'You are not able to rejoin this community.';
        }

        if ($community->archived_at !== null) {
            return 'This community has been archived.';
        }

        if ($community->open_at !== null && now()->lessThan($community->open_at)) {
            return 'This community opens on '.$community->open_at->toFormattedDateString().'.';
        }

        if ($community->close_at !== null && now()->greaterThan($community->close_at)) {
            return 'This community has closed.';
        }

        $tier = static::paidTicketType($user, $community->event);

        if ($tier === null) {
            return 'A paid ticket for this event is required to join.';
        }

        if (! $community->allowsTicketType($tier)) {
            return 'Your ticket type is not eligible for this community.';
        }

        return null;
    }

    public static function canJoin(EventCommunity $community, User $user): bool
    {
        return static::joinRefusal($community, $user) === null;
    }

    /**
     * Voluntary join. The membership row is reused so a rejoin keeps its history.
     *
     * @return array{joined: bool, message: string, participant: ?ConversationParticipant}
     */
    public static function join(EventCommunity $community, User $user): array
    {
        $refusal = static::joinRefusal($community, $user);

        if ($refusal !== null) {
            return ['joined' => false, 'message' => $refusal, 'participant' => null];
        }

        $participant = ConversationParticipant::updateOrCreate(
            [
                'conversation_id' => $community->conversation_id,
                'user_id' => $user->id,
            ],
            [
                'role' => static::isOrganizer($community, $user) ? 'admin' : 'member',
                'joined_at' => now(),
                'deleted_at' => null,
                'banned_at' => null,
                'ban_reason' => null,
                'cleared_at' => null,
            ]
        );

        return ['joined' => true, 'message' => 'You joined the community.', 'participant' => $participant];
    }

    public static function leave(EventCommunity $community, User $user): bool
    {
        $participant = static::participant($community, $user);

        if ($participant === null || $participant->deleted_at !== null) {
            return false;
        }

        // Soft-remove: the rows that prove this person was a member stay for moderation.
        $participant->deleted_at = now();
        $participant->save();

        return true;
    }

    /** New messages are refused once the community is archived or outside its window. */
    public static function canSend(EventCommunity $community, User $user): ?string
    {
        if (! static::isMember($community, $user) && ! static::isManager($community, $user)) {
            return 'Join the community to take part.';
        }

        if ($community->isReadOnly()) {
            return 'This community is read-only now that the event has ended.';
        }

        if ($community->announcement_only && ! static::isManager($community, $user)) {
            return 'Only the organiser can post in this community right now.';
        }

        return null;
    }

    public static function memberCount(EventCommunity $community): int
    {
        if ($community->conversation_id === null) {
            return 0;
        }

        return ConversationParticipant::where('conversation_id', $community->conversation_id)
            ->whereNull('deleted_at')
            ->whereNull('banned_at')
            ->count();
    }

    /** Member ids who want community messages, excluding the sender and muted members. */
    public static function notificationRecipients(EventCommunity $community, User $sender): \Illuminate\Support\Collection
    {
        if ($community->conversation_id === null) {
            return collect();
        }

        return ConversationParticipant::query()
            ->where('conversation_id', $community->conversation_id)
            ->where('user_id', '!=', $sender->id)
            ->whereNull('deleted_at')
            ->whereNull('banned_at')
            ->where(fn ($q) => $q->whereNull('muted_until')->orWhere('muted_until', '<=', now()))
            ->pluck('user_id');
    }

    /** Ban is a permanent removal until an organiser lifts it. */
    public static function ban(EventCommunity $community, User $target, User $actor, ?string $reason = null): ConversationParticipant
    {
        $participant = ConversationParticipant::updateOrCreate(
            ['conversation_id' => $community->conversation_id, 'user_id' => $target->id],
            ['role' => 'member', 'deleted_at' => now()]
        );

        $participant->banned_at = now();
        $participant->ban_reason = $reason;
        $participant->save();

        return $participant;
    }

    public static function unban(EventCommunity $community, User $target): void
    {
        $participant = static::participant($community, $target);

        if ($participant !== null) {
            $participant->banned_at = null;
            $participant->ban_reason = null;
            $participant->save();
        }
    }

    /** Organiser can close, archive and reopen without losing the chat history. */
    public static function updateSettings(EventCommunity $community, array $attributes): EventCommunity
    {
        $community->fill($attributes);
        $community->save();

        return $community->fresh(['event', 'conversation']);
    }
}
