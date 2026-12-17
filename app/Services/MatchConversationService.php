<?php

namespace App\Services;

use App\Http\Resources\UserResource;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\EventMatch;
use App\Models\MatchConfirmation;
use App\Models\MatchLocationShare;
use App\Models\MatchRequest;
use App\Models\MatchingGroup;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Temporary match chats and the move into ordinary messaging.
 *
 * A temporary chat is a normal conversation carrying match_id, so messages,
 * attachments, voice notes, replies, delivery and read receipts all reuse the
 * existing messaging code. The normal inbox filters match_id out. Confirmation
 * clears the link (or merges into an existing permanent thread) inside one
 * transaction, which is what keeps history, timestamps and attachments intact.
 */
class MatchConversationService
{
    public function createIndividualMatch(Event $event, User $a, User $b, ?MatchRequest $source = null): EventMatch
    {
        $existing = EventMatch::where('event_id', $event->id)
            ->where('kind', EventMatch::KIND_INDIVIDUAL)
            ->open()
            ->where(function ($q) use ($a, $b) {
                $q->where(function ($inner) use ($a, $b) {
                    $inner->where('requester_id', $a->id)->where('recipient_id', $b->id);
                })->orWhere(function ($inner) use ($a, $b) {
                    $inner->where('requester_id', $b->id)->where('recipient_id', $a->id);
                });
            })
            ->first();

        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($event, $a, $b, $source) {
            $match = EventMatch::create([
                'event_id' => $event->id,
                'kind' => EventMatch::KIND_INDIVIDUAL,
                'requester_id' => $a->id,
                'recipient_id' => $b->id,
                'match_request_id' => $source?->id,
                'status' => EventMatch::STATUS_INITIATED,
                'expires_at' => $event->matchingEndsAt(),
            ]);

            $this->openTemporaryConversation($match, [$a->id, $b->id], false, null);

            return $match->fresh();
        });
    }

    public function createGroupMatch(Event $event, User $requester, MatchingGroup $group, ?MatchRequest $source = null): EventMatch
    {
        if (! $group->isFullyEligible()) {
            throw new AuthorizationException('Every group member must finish matching onboarding before the group can match.');
        }

        $memberIds = $group->eligibleMembers()->pluck('user_id')->all();
        $ids = array_values(array_unique(array_merge([$requester->id], $memberIds)));

        $existing = EventMatch::where('event_id', $event->id)
            ->where('kind', EventMatch::KIND_GROUP)
            ->where('matching_group_id', $group->id)
            ->where('requester_id', $requester->id)
            ->open()
            ->first();

        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($event, $requester, $group, $ids, $source) {
            $match = EventMatch::create([
                'event_id' => $event->id,
                'kind' => EventMatch::KIND_GROUP,
                'requester_id' => $requester->id,
                'matching_group_id' => $group->id,
                'match_request_id' => $source?->id,
                'status' => EventMatch::STATUS_INITIATED,
                'expires_at' => $event->matchingEndsAt(),
            ]);

            $this->openTemporaryConversation($match, $ids, count($ids) > 2, $group->name);

            return $match->fresh();
        });
    }

    private function openTemporaryConversation(EventMatch $match, array $userIds, bool $isGroup, ?string $name): Conversation
    {
        $conversation = Conversation::create([
            'is_group' => $isGroup,
            'name' => $name,
            'event_id' => $match->event_id,
            'match_id' => $match->id,
        ]);

        $conversation->participants()->createMany(
            collect($userIds)->map(fn ($id) => ['user_id' => $id, 'role' => 'member'])->all()
        );

        $match->conversation_id = $conversation->id;
        $match->status = EventMatch::STATUS_ACTIVE;
        $match->save();

        $event = $match->event;

        foreach (User::whereIn('id', $userIds)->whereKeyNot($match->requester_id)->get() as $participant) {
            Notification::record(
                'match_created',
                $participant,
                $isGroup ? 'New group match' : 'New match',
                $isGroup
                    ? 'You matched with '.$name.' at '.$event->event_name.'. Say hello in Match Chats.'
                    : 'You and '.($match->requester?->full_name ?: 'an attendee').' matched at '.$event->event_name.'. Say hello in Match Chats.',
                $match,
                $match->requester,
                [
                    'match_id' => (int) $match->id,
                    'conversation_id' => (int) $conversation->id,
                    'event_id' => (int) $event->id,
                    'event_name' => $event->event_name,
                    'kind' => $match->kind,
                ]
            );
        }

        return $conversation;
    }

    public function requireParticipant(EventMatch $match, User $user): void
    {
        if (! $match->involves($user)) {
            throw new AuthorizationException('You are not part of this match.');
        }

        $conversation = $match->conversation_id
            ? Conversation::find($match->conversation_id)
            : ($match->permanent_conversation_id ? Conversation::find($match->permanent_conversation_id) : null);

        if ($conversation && ! $conversation->participants()->where('user_id', $user->id)->whereNull('deleted_at')->exists()) {
            throw new AuthorizationException('You are not part of this conversation.');
        }
    }

    /**
     * Record one person's decision to keep talking. The transfer only happens once
     * every participant has confirmed — for a group that means every member.
     */
    public function confirm(EventMatch $match, User $user): array
    {
        $this->requireParticipant($match, $user);

        if (! $match->isOpen()) {
            throw new AuthorizationException('This match has ended or expired.');
        }

        if ($match->isConfirmed()) {
            return ['match' => $match, 'confirmed' => true, 'conversation_id' => (int) $match->permanent_conversation_id];
        }

        MatchConfirmation::firstOrCreate(
            ['event_match_id' => $match->id, 'user_id' => $user->id],
            ['confirmed_at' => now()]
        );

        $required = $match->participantIds();
        $confirmed = MatchConfirmation::where('event_match_id', $match->id)->pluck('user_id')->all();
        $waiting = array_values(array_diff(array_map('intval', $required), array_map('intval', $confirmed)));

        if (count($waiting) > 0) {
            $match->status = EventMatch::STATUS_AWAITING;
            $match->save();

            foreach (User::whereIn('id', $waiting)->get() as $other) {
                Notification::record(
                    'match_confirmation_request',
                    $other,
                    'Keep this conversation?',
                    ($user->full_name ?: 'Your match').' wants to keep talking after the event. Confirm to move the chat into Messages.',
                    $match,
                    $user,
                    [
                        'match_id' => (int) $match->id,
                        'conversation_id' => (int) $match->conversation_id,
                        'event_id' => (int) $match->event_id,
                    ]
                );
            }

            return ['match' => $match->fresh(), 'confirmed' => false, 'waiting_for' => $waiting];
        }

        $conversation = $this->transfer($match);

        return ['match' => $match->fresh(), 'confirmed' => true, 'conversation_id' => (int) $conversation->id];
    }

    /**
     * Move the temporary thread into ordinary messaging without rewriting history.
     * Messages keep their ids, so attachments, replies, reads and timestamps survive.
     */
    public function transfer(EventMatch $match): Conversation
    {
        return DB::transaction(function () use ($match) {
            $locked = EventMatch::whereKey($match->id)->lockForUpdate()->first();

            if (! $locked) {
                throw new AuthorizationException('This match no longer exists.');
            }

            if ($locked->isConfirmed() && $locked->permanent_conversation_id) {
                return Conversation::findOrFail($locked->permanent_conversation_id);
            }

            $ids = array_map('intval', $locked->participantIds());
            sort($ids);

            $temporary = $locked->conversation_id ? Conversation::find($locked->conversation_id) : null;
            $existing = $this->findPermanentConversation($ids, $locked->kind === EventMatch::KIND_GROUP);

            if ($existing) {
                if ($temporary) {
                    Message::where('conversation_id', $temporary->id)->update(['conversation_id' => $existing->id]);
                }

                foreach ($ids as $id) {
                    $existing->participants()->updateOrCreate(
                        ['user_id' => $id],
                        ['role' => 'member', 'deleted_at' => null, 'cleared_at' => null]
                    );
                }

                $target = $existing;

                if ($temporary) {
                    $this->destroyConversation($temporary, false);
                }
            } else {
                if (! $temporary) {
                    $temporary = Conversation::create([
                        'is_group' => $locked->kind === EventMatch::KIND_GROUP,
                        'name' => $locked->kind === EventMatch::KIND_GROUP ? $locked->group?->name : null,
                        'event_id' => $locked->event_id,
                    ]);

                    $temporary->participants()->createMany(
                        collect($ids)->map(fn ($id) => ['user_id' => $id, 'role' => 'member'])->all()
                    );
                }

                $temporary->match_id = null;
                $temporary->save();
                $target = $temporary;
            }

            $locked->permanent_conversation_id = $target->id;
            $locked->conversation_id = null;
            $locked->status = EventMatch::STATUS_CONFIRMED;
            $locked->confirmed_at = now();
            $locked->save();

            foreach (User::whereIn('id', $ids)->get() as $participant) {
                Notification::record(
                    'match_confirmed',
                    $participant,
                    'Match confirmed',
                    'This conversation is now in your Messages and stays after the event.',
                    $locked,
                    null,
                    [
                        'match_id' => (int) $locked->id,
                        'conversation_id' => (int) $target->id,
                        'event_id' => (int) $locked->event_id,
                    ]
                );
            }

            return $target;
        });
    }

    /** A permanent thread with exactly this participant set, so confirmation never duplicates one. */
    private function findPermanentConversation(array $sortedIds, bool $isGroup): ?Conversation
    {
        $candidates = Conversation::permanent()
            ->where('is_group', $isGroup)
            ->whereHas('participants', fn ($q) => $q->whereIn('user_id', $sortedIds))
            ->with(['participants' => fn ($q) => $q->whereNull('deleted_at')])
            ->get();

        foreach ($candidates as $candidate) {
            $present = $candidate->participants->pluck('user_id')->map(fn ($id) => (int) $id)->sort()->values()->all();

            if ($present === $sortedIds) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * End an unconfirmed match: the temporary thread and its media are destroyed for
     * everyone, and only the status row survives. A confirmed match keeps its
     * permanent conversation, which now belongs to ordinary messaging.
     */
    public function end(EventMatch $match, User $user): EventMatch
    {
        $this->requireParticipant($match, $user);

        if (in_array($match->status, [EventMatch::STATUS_ENDED, EventMatch::STATUS_EXPIRED], true)) {
            return $match;
        }

        DB::transaction(function () use ($match, $user) {
            $locked = EventMatch::whereKey($match->id)->lockForUpdate()->first();

            $this->stopLocationSharing($locked);

            if (! $locked->isConfirmed() && $locked->conversation_id) {
                $conversation = Conversation::find($locked->conversation_id);

                if ($conversation) {
                    $this->destroyConversation($conversation, true);
                }
            }

            $locked->conversation_id = null;
            $locked->status = EventMatch::STATUS_ENDED;
            $locked->ended_at = now();
            $locked->ended_by = $user->id;
            $locked->save();

            $this->clearPairSwipes($locked);
        });

        return $match->fresh();
    }

    /**
     * An ended pair starts over: the recorded likes are dropped so meeting again
     * takes a fresh mutual decision rather than silently reusing the old one.
     */
    private function clearPairSwipes(EventMatch $match): void
    {
        if ($match->kind !== EventMatch::KIND_INDIVIDUAL || ! $match->recipient_id) {
            return;
        }

        $pairs = [
            [$match->requester_id, $match->recipient_id],
            [$match->recipient_id, $match->requester_id],
        ];

        foreach ($pairs as [$from, $to]) {
            \App\Models\MatchSwipe::where('event_id', $match->event_id)
                ->where('user_id', $from)
                ->where('target_type', \App\Models\MatchSwipe::TARGET_USER)
                ->where('target_id', $to)
                ->delete();
        }
    }

    public function stopLocationSharing(EventMatch $match): void
    {
        MatchLocationShare::where('event_match_id', $match->id)->update([
            'status' => MatchLocationShare::STATUS_STOPPED,
            'latitude' => null,
            'longitude' => null,
            'accuracy_metres' => null,
            'heading_degrees' => null,
            'shared_at' => null,
        ]);
    }

    /** Delete the stored media first, then let the foreign keys cascade the rows. */
    private function destroyConversation(Conversation $conversation, bool $deleteMessages): void
    {
        if ($deleteMessages) {
            $paths = MessageAttachment::whereIn(
                'message_id',
                Message::where('conversation_id', $conversation->id)->select('id')
            )->pluck('path');

            foreach ($paths as $path) {
                Storage::disk('local')->delete($path);
            }
        }

        $conversation->delete();
    }

    /**
     * Event-end sweep. Discovery closes, unconfirmed threads are destroyed, location
     * sharing stops, and anything already transferred is left alone.
     */
    public function expireEvent(Event $event): array
    {
        $counts = ['availabilities' => 0, 'matches_expired' => 0, 'conversations_removed' => 0, 'groups' => 0];

        $availabilities = \App\Models\MatchAvailability::where('event_id', $event->id)
            ->whereNotIn('status', [\App\Models\MatchAvailability::STATUS_EXPIRED, \App\Models\MatchAvailability::STATUS_WITHDRAWN])
            ->get();

        foreach ($availabilities as $availability) {
            $availability->forgetMedia();
            $availability->onboarding_completed_at = null;
            $availability->status = \App\Models\MatchAvailability::STATUS_EXPIRED;
            $availability->save();
            $counts['availabilities']++;
        }

        $matches = EventMatch::where('event_id', $event->id)->open()->get();

        foreach ($matches as $match) {
            if ($match->isConfirmed()) {
                $this->stopLocationSharing($match);
                continue;
            }

            DB::transaction(function () use ($match, &$counts) {
                $locked = EventMatch::whereKey($match->id)->lockForUpdate()->first();
                $this->stopLocationSharing($locked);

                if ($locked->conversation_id) {
                    $conversation = Conversation::find($locked->conversation_id);

                    if ($conversation) {
                        $this->destroyConversation($conversation, true);
                        $counts['conversations_removed']++;
                    }
                }

                $locked->conversation_id = null;
                $locked->status = EventMatch::STATUS_EXPIRED;
                $locked->ended_at = now();
                $locked->save();
                $this->clearPairSwipes($locked);
                $counts['matches_expired']++;
            });
        }

        // Confirmed matches keep their permanent thread but must stop sharing location.
        EventMatch::where('event_id', $event->id)
            ->where('status', EventMatch::STATUS_CONFIRMED)
            ->get()
            ->each(fn (EventMatch $match) => $this->stopLocationSharing($match));

        $counts['groups'] = MatchingGroup::where('event_id', $event->id)
            ->where('status', '!=', MatchingGroup::STATUS_EXPIRED)
            ->update(['status' => MatchingGroup::STATUS_EXPIRED]);

        MatchRequest::where('event_id', $event->id)
            ->where('status', MatchRequest::STATUS_PENDING)
            ->update(['status' => MatchRequest::STATUS_CANCELED, 'decided_at' => now()]);

        return $counts;
    }

    public function payload(EventMatch $match, User $viewer): array
    {
        $match->loadMissing(['event', 'requester', 'recipient', 'group', 'confirmations.user']);

        $conversationId = $match->conversation_id ?: $match->permanent_conversation_id;
        $participantIds = $match->participantIds();
        $confirmedIds = $match->confirmations->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        return [
            'id' => (int) $match->id,
            'kind' => $match->kind,
            'status' => $match->status,
            'event' => $match->event ? [
                'id' => (int) $match->event->id,
                'event_name' => $match->event->event_name,
            ] : null,
            'conversation_id' => $conversationId ? (int) $conversationId : null,
            'is_temporary' => $match->conversation_id !== null,
            'requester' => UserResource::public($match->requester),
            'recipient' => $match->recipient ? UserResource::public($match->recipient) : null,
            'group' => $match->group ? [
                'id' => (int) $match->group->id,
                'name' => $match->group->name,
            ] : null,
            'participants' => User::whereIn('id', $participantIds)->get()
                ->map(fn ($user) => UserResource::public($user) + [
                    'has_confirmed' => in_array((int) $user->id, $confirmedIds, true),
                ])->values()->all(),
            'i_have_confirmed' => in_array((int) $viewer->id, $confirmedIds, true),
            'waiting_for' => array_values(array_diff(
                array_map('intval', $participantIds),
                array_map('intval', $confirmedIds)
            )),
            'confirmed_at' => optional($match->confirmed_at)->toIso8601String(),
            'ended_at' => optional($match->ended_at)->toIso8601String(),
            'expires_at' => optional($match->expires_at)->toIso8601String(),
            'meeting_point' => $match->meeting_point_name ? [
                'name' => $match->meeting_point_name,
                'latitude' => $match->meeting_point_latitude,
                'longitude' => $match->meeting_point_longitude,
            ] : null,
        ];
    }
}