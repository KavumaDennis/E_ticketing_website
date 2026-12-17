<?php

namespace App\Services\Marketing;

use App\Models\Conversation;
use App\Models\Event;
use App\Models\EventSquadDrop;
use App\Models\EventSquadMember;
use App\Models\Message;
use App\Models\Notification;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Services\RewardService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Squad / Group Ticket Drops ("Rally Your Crew") — Full Event Lifecycle Engine.
 *
 * Pre-event:
 *  - Private (`friends_only`) or public (`open_crew`) Squad creation with organizer perks
 *  - Anti-farming 1-squad-per-event enforcement + capacity protection
 *  - Group ticket transfer enrollment ("Captain buys x4 and transfers passes")
 *  - Auto Squad Huddle group chat & unpaid member nudges
 *
 * Live / Door Check-in:
 *  - Squad Arrival Radar notifications when squadmates scan in
 *  - Full-Squad Attendance Bonus when the whole crew checks in
 */
class SquadDropService
{
    public function createSquad(
        Event $event,
        User $leader,
        string $name,
        int $targetSize = 4,
        string $visibility = EventSquadDrop::VISIBILITY_OPEN_CREW
    ): EventSquadDrop {
        if (! $event->isUpcoming()) {
            throw new RuntimeException('Squad Drops are only available for upcoming events.');
        }

        $campaign = app(AttributionService::class)->campaignFor($event);
        if (! $campaign->is_enabled || $campaign->squads_enabled === false) {
            throw new RuntimeException('Squad Drops are not enabled for this event.');
        }

        if ($this->findActiveMembershipForEvent($event->id, $leader->id) !== null) {
            throw new RuntimeException('You are already in an active Squad for this event.');
        }

        $min = max(
            (int) config('marketing.squads.min_size', 3),
            (int) ($campaign->squad_min_size ?: 3)
        );
        $max = (int) config('marketing.squads.max_size', 10);
        $targetSize = max($min, min($max, $targetSize));

        $normalizedVisibility = $visibility === EventSquadDrop::VISIBILITY_FRIENDS_ONLY
            ? EventSquadDrop::VISIBILITY_FRIENDS_ONLY
            : EventSquadDrop::VISIBILITY_OPEN_CREW;

        $perkTokens = $campaign->squad_perk_tokens !== null
            ? max(0, (int) $campaign->squad_perk_tokens)
            : (int) config('marketing.squads.default_perk_tokens_per_member', 1500);
        $organizerPerkLabel = trim((string) ($campaign->squad_organizer_perk_label ?? '')) ?: null;

        $expiresHours = (int) config('marketing.squads.default_expires_hours', 72);
        $eventStart = $event->startsAt();
        $expiresAt = now()->addHours($expiresHours);
        if ($eventStart && $eventStart->isFuture() && $eventStart->lessThan($expiresAt)) {
            $expiresAt = $eventStart;
        }

        return DB::transaction(function () use (
            $event,
            $leader,
            $name,
            $targetSize,
            $normalizedVisibility,
            $perkTokens,
            $organizerPerkLabel,
            $expiresAt
        ) {
            // Re-check under transaction lock to prevent concurrent duplicate creation.
            if ($this->findActiveMembershipForEvent($event->id, $leader->id) !== null) {
                throw new RuntimeException('You are already in an active Squad for this event.');
            }

            $code = $this->uniqueCode();

            $squad = EventSquadDrop::create([
                'code' => $code,
                'event_id' => $event->id,
                'leader_user_id' => $leader->id,
                'name' => trim($name) ?: ($leader->first_name ?: $leader->username)."'s Squad",
                'visibility' => $normalizedVisibility,
                'target_size' => $targetSize,
                'current_paid_count' => 0,
                'perk_type' => $organizerPerkLabel ? 'tokens_and_perk' : 'tokens_cashback',
                'perk_tokens_per_member' => $perkTokens,
                'organizer_perk_label' => $organizerPerkLabel,
                'status' => EventSquadDrop::STATUS_OPEN,
                'expires_at' => $expiresAt,
            ]);

            $existingPaid = $this->findEligiblePaidPurchase($event->id, $leader->id);
            $checkedInAt = TicketCheckIn::where('event_id', $event->id)
                ->where('user_id', $leader->id)
                ->value('checked_in_at');

            EventSquadMember::create([
                'squad_drop_id' => $squad->id,
                'user_id' => $leader->id,
                'ticket_purchase_id' => $existingPaid?->id,
                'status' => $existingPaid ? EventSquadMember::STATUS_PAID : EventSquadMember::STATUS_JOINED,
                'joined_at' => now(),
                'paid_at' => $existingPaid ? now() : null,
                'checked_in_at' => $checkedInAt,
            ]);

            if ($existingPaid) {
                $squad->update(['current_paid_count' => 1]);
            }

            return $squad->load(['event', 'leader', 'members.user']);
        });
    }

    public function joinSquad(EventSquadDrop $squad, User $user): EventSquadMember
    {
        if ($squad->isExpired()) {
            if ($squad->status === EventSquadDrop::STATUS_OPEN) {
                $squad->update(['status' => EventSquadDrop::STATUS_EXPIRED]);
            }
            throw new RuntimeException('This Squad Drop has expired.');
        }

        $campaign = app(AttributionService::class)->campaignFor($squad->event ?? Event::findOrFail($squad->event_id));
        if (! $campaign->is_enabled || $campaign->squads_enabled === false) {
            throw new RuntimeException('Squad Drops are not enabled for this event.');
        }

        return DB::transaction(function () use ($squad, $user) {
            /** @var EventSquadDrop $locked */
            $locked = EventSquadDrop::whereKey($squad->id)->lockForUpdate()->firstOrFail();

            $existing = EventSquadMember::where('squad_drop_id', $locked->id)
                ->where('user_id', $user->id)
                ->first();

            if ($existing) {
                return $existing->load('user');
            }

            if ($locked->isExpired()) {
                if ($locked->status === EventSquadDrop::STATUS_OPEN) {
                    $locked->update(['status' => EventSquadDrop::STATUS_EXPIRED]);
                }
                throw new RuntimeException('This Squad Drop has expired.');
            }

            if (
                $locked->status === EventSquadDrop::STATUS_UNLOCKED
                || (int) $locked->current_paid_count >= (int) $locked->target_size
            ) {
                throw new RuntimeException('This Squad Drop is already full and unlocked! Start a new Squad for your crew.');
            }

            // Prevent joining multiple squads on the same event to farm perks.
            $otherActive = $this->findActiveMembershipForEvent($locked->event_id, $user->id, $locked->id);
            if ($otherActive !== null) {
                $otherSquad = $otherActive->squadDrop;
                $isCommitted = $otherActive->status === EventSquadMember::STATUS_PAID
                    || $otherActive->perk_awarded_at !== null
                    || ($otherSquad && (int) $otherSquad->leader_user_id === (int) $user->id);

                if ($isCommitted) {
                    throw new RuntimeException('You are already locked into another Squad for this event.');
                }

                // Unpaid non-leader who previously browsed/tapped another squad can switch cleanly.
                $otherActive->delete();
            }

            $existingPaid = $this->findEligiblePaidPurchase($locked->event_id, $user->id);
            $checkedInAt = TicketCheckIn::where('event_id', $locked->event_id)
                ->where('user_id', $user->id)
                ->value('checked_in_at');

            $member = EventSquadMember::create([
                'squad_drop_id' => $locked->id,
                'user_id' => $user->id,
                'ticket_purchase_id' => $existingPaid?->id,
                'status' => $existingPaid ? EventSquadMember::STATUS_PAID : EventSquadMember::STATUS_JOINED,
                'joined_at' => now(),
                'paid_at' => $existingPaid ? now() : null,
                'checked_in_at' => $checkedInAt,
            ]);

            $this->syncParticipantIntoSquadChat($locked, $user->id);

            $wasOpen = $locked->status === EventSquadDrop::STATUS_OPEN;
            if ($existingPaid) {
                $this->recalculateAndUnlockLocked($locked->id);
                $locked->refresh();
            }

            if ($wasOpen && $locked->status === EventSquadDrop::STATUS_OPEN) {
                $this->notifySquadProgress($locked, $user, (bool) $existingPaid);
            }

            return $member->fresh(['user']);
        });
    }

    /**
     * Called inside PaymentFulfillmentService::finalizePaid when a purchase tied to a Squad becomes paid.
     */
    public function handlePaidSquadPurchase(TicketPurchase $purchase): void
    {
        if (! $purchase->squad_drop_id || $purchase->status !== 'paid' || $purchase->gifted_by_user_id !== null) {
            return;
        }

        DB::transaction(function () use ($purchase) {
            /** @var EventSquadDrop|null $squad */
            $squad = EventSquadDrop::whereKey($purchase->squad_drop_id)->lockForUpdate()->first();
            if (! $squad || (int) $squad->event_id !== (int) $purchase->event_id) {
                return;
            }

            $existing = EventSquadMember::where('squad_drop_id', $squad->id)
                ->where('user_id', $purchase->user_id)
                ->first();

            // Block uncapped late free-riders who weren't members before the squad filled & unlocked.
            if (! $existing && (
                $squad->status === EventSquadDrop::STATUS_UNLOCKED
                || (int) $squad->current_paid_count >= (int) $squad->target_size
            )) {
                return;
            }

            // Block users already paid/rewarded in another squad for the same event.
            $otherPaid = EventSquadMember::where('user_id', $purchase->user_id)
                ->where('squad_drop_id', '!=', $squad->id)
                ->where(function ($q) {
                    $q->where('status', EventSquadMember::STATUS_PAID)
                        ->orWhereNotNull('perk_awarded_at');
                })
                ->whereHas('squadDrop', fn ($q) => $q->where('event_id', $squad->event_id))
                ->exists();

            if ($otherPaid) {
                return;
            }

            $wasAlreadyPaid = $existing && $existing->status === EventSquadMember::STATUS_PAID;
            $wasOpen = $squad->status === EventSquadDrop::STATUS_OPEN;

            $member = $existing ?: EventSquadMember::create([
                'squad_drop_id' => $squad->id,
                'user_id' => $purchase->user_id,
                'status' => EventSquadMember::STATUS_JOINED,
                'joined_at' => now(),
            ]);

            $member->update([
                'ticket_purchase_id' => $purchase->id,
                'status' => EventSquadMember::STATUS_PAID,
                'paid_at' => $member->paid_at ?? now(),
            ]);

            $this->syncParticipantIntoSquadChat($squad, (int) $purchase->user_id);
            $this->recalculateAndUnlockLocked($squad->id);

            $squad->refresh();
            if (! $wasAlreadyPaid && $wasOpen && $squad->status === EventSquadDrop::STATUS_OPEN && $purchase->user) {
                $this->notifySquadProgress($squad, $purchase->user, true);
            }
        });
    }

    /**
     * When a Squad Captain (or member) buys multiple tickets in one order and transfers passes
     * to friends, automatically enroll the recipient into the sender's Squad on acceptance
     * while preventing single-ticket transfer-bouncing.
     */
    public function handleTransferredTicketAccepted(
        Ticket $ticket,
        ?TicketPurchase $originalPurchase,
        TicketPurchase $newPurchase,
        ?User $sender,
        User $recipient
    ): void {
        if (! $sender || (int) $sender->id === (int) $recipient->id) {
            return;
        }

        DB::transaction(function () use ($ticket, $originalPurchase, $newPurchase, $sender, $recipient) {
            $senderMember = EventSquadMember::where('user_id', $sender->id)
                ->whereHas('squadDrop', function ($q) use ($ticket, $originalPurchase) {
                    $q->where('event_id', $ticket->event_id)
                        ->whereIn('status', [EventSquadDrop::STATUS_OPEN, EventSquadDrop::STATUS_UNLOCKED]);
                    if ($originalPurchase?->squad_drop_id) {
                        $q->where('id', $originalPurchase->squad_drop_id);
                    }
                })
                ->first();

            if (! $senderMember) {
                return;
            }

            /** @var EventSquadDrop|null $squad */
            $squad = EventSquadDrop::whereKey($senderMember->squad_drop_id)->lockForUpdate()->first();
            if (! $squad || $squad->isExpired()) {
                return;
            }

            // Anti-bounce check: if sender transferred away their last ticket for this event,
            // downgrade sender from 'paid' back to 'joined' before enrolling recipient.
            $senderStillHoldsTicket = Ticket::where('event_id', $ticket->event_id)
                ->where('id', '!=', $ticket->id)
                ->whereHas('purchase', fn ($q) => $q
                    ->where('event_id', $ticket->event_id)
                    ->where('user_id', $sender->id)
                    ->where('status', 'paid'))
                ->exists();

            if (! $senderStillHoldsTicket && $senderMember->status === EventSquadMember::STATUS_PAID && $senderMember->perk_awarded_at === null) {
                $senderMember->update([
                    'status' => EventSquadMember::STATUS_JOINED,
                    'ticket_purchase_id' => null,
                    'paid_at' => null,
                ]);
            }

            // Skip if recipient is already locked into another squad on this event.
            if ($this->findActiveMembershipForEvent($ticket->event_id, $recipient->id, $squad->id) !== null) {
                $this->recalculateAndUnlockLocked($squad->id);

                return;
            }

            $recipientMember = EventSquadMember::where('squad_drop_id', $squad->id)
                ->where('user_id', $recipient->id)
                ->first();

            if (! $recipientMember && (
                $squad->status === EventSquadDrop::STATUS_UNLOCKED
                || (int) $squad->current_paid_count >= (int) $squad->target_size
            )) {
                $this->recalculateAndUnlockLocked($squad->id);

                return;
            }

            $newPurchase->update(['squad_drop_id' => $squad->id]);

            if ($recipientMember) {
                $recipientMember->update([
                    'ticket_purchase_id' => $newPurchase->id,
                    'status' => EventSquadMember::STATUS_PAID,
                    'paid_at' => $recipientMember->paid_at ?? now(),
                ]);
            } else {
                EventSquadMember::create([
                    'squad_drop_id' => $squad->id,
                    'user_id' => $recipient->id,
                    'ticket_purchase_id' => $newPurchase->id,
                    'status' => EventSquadMember::STATUS_PAID,
                    'joined_at' => now(),
                    'paid_at' => now(),
                ]);
            }

            $this->syncParticipantIntoSquadChat($squad, $recipient->id);

            $wasOpen = $squad->status === EventSquadDrop::STATUS_OPEN;
            $this->recalculateAndUnlockLocked($squad->id);
            $squad->refresh();

            if ($wasOpen && $squad->status === EventSquadDrop::STATUS_OPEN) {
                $this->notifySquadProgress($squad, $recipient, true);
            }
        });
    }

    /**
     * Event Night: Squad Arrival Radar + Full-Squad Attendance Bonus when everyone scans in at the gate.
     */
    public function handleMemberCheckedIn(TicketCheckIn $checkIn): void
    {
        DB::transaction(function () use ($checkIn) {
            $member = EventSquadMember::where('user_id', $checkIn->user_id)
                ->whereHas('squadDrop', fn ($q) => $q
                    ->where('event_id', $checkIn->event_id)
                    ->whereIn('status', [EventSquadDrop::STATUS_OPEN, EventSquadDrop::STATUS_UNLOCKED]))
                ->first();

            if (! $member) {
                return;
            }

            /** @var EventSquadDrop|null $squad */
            $squad = EventSquadDrop::whereKey($member->squad_drop_id)->lockForUpdate()->first();
            if (! $squad) {
                return;
            }

            if ($member->checked_in_at === null) {
                $member->update(['checked_in_at' => $checkIn->checked_in_at ?? now()]);
            }

            $members = EventSquadMember::where('squad_drop_id', $squad->id)
                ->with('user')
                ->get();
            $paidMembers = $members->where('status', EventSquadMember::STATUS_PAID);
            $checkedInPaid = $paidMembers->whereNotNull('checked_in_at');

            $event = $squad->event;
            $arrivedUser = $checkIn->relationLoaded('user') ? $checkIn->user : User::find($checkIn->user_id);

            if ($event && $arrivedUser) {
                $arrivedName = $arrivedUser->first_name ?: $arrivedUser->full_name ?: $arrivedUser->username ?: 'Your squadmate';
                $checkedCount = $checkedInPaid->count();
                $totalPaid = max(1, $paidMembers->count());

                foreach ($paidMembers as $peer) {
                    if (! $peer->user || (int) $peer->user_id === (int) $arrivedUser->id) {
                        continue;
                    }
                    Notification::record(
                        'squad_checkin',
                        $peer->user,
                        'Squadmate Checked In!',
                        "{$arrivedName} just scanned into {$event->event_name} ({$checkedCount}/{$totalPaid} of {$squad->name} inside).",
                        $event,
                        $arrivedUser,
                        $event->activityPreview() + [
                            'squad_code' => $squad->code,
                            'conversation_id' => $squad->conversation_id,
                        ],
                        'info'
                    );
                }
            }

            // Full-Squad Attendance Bonus: every member scanned in on an unlocked Squad!
            if (
                $squad->status === EventSquadDrop::STATUS_UNLOCKED
                && $squad->full_checkin_bonus_awarded_at === null
                && $checkedInPaid->count() >= (int) $squad->target_size
            ) {
                $bonusTokens = max(0, (int) config('marketing.squads.full_checkin_bonus_tokens', 500));
                $squad->update(['full_checkin_bonus_awarded_at' => now()]);

                if ($bonusTokens > 0) {
                    foreach ($checkedInPaid as $m) {
                        if (! $m->user) {
                            continue;
                        }
                        RewardService::earn(
                            $m->user,
                            $bonusTokens,
                            "Full Squad Checked In: {$squad->name}",
                            EventSquadDrop::class,
                            (int) $squad->id,
                            'squad_full_checkin_ev:'.$squad->event_id.':'.$m->user_id,
                            ['event_id' => (int) $squad->event_id, 'squad_code' => $squad->code]
                        );
                        if ($event) {
                            Notification::record(
                                'squad_unlocked',
                                $m->user,
                                'Full Squad Inside! Bonus Unlocked',
                                "All {$squad->target_size} members of {$squad->name} checked in at {$event->event_name}! +{$bonusTokens} attendance bonus tokens earned.",
                                $event,
                                $arrivedUser,
                                $event->activityPreview() + [
                                    'squad_code' => $squad->code,
                                    'tokens' => $bonusTokens,
                                    'conversation_id' => $squad->conversation_id,
                                ],
                                'success'
                            );
                        }
                    }
                }
            }
        });
    }

    /**
     * Create or return the Squad Huddle group conversation for all current Squad members.
     */
    public function ensureConversation(EventSquadDrop $squad, User $actor): Conversation
    {
        $isMember = EventSquadMember::where('squad_drop_id', $squad->id)
            ->where('user_id', $actor->id)
            ->exists();

        if (! $isMember && (int) $squad->leader_user_id !== (int) $actor->id) {
            throw new RuntimeException('Join this Squad first to open the Squad Huddle chat.');
        }

        return DB::transaction(function () use ($squad, $actor) {
            /** @var EventSquadDrop $locked */
            $locked = EventSquadDrop::whereKey($squad->id)->lockForUpdate()->firstOrFail();
            $memberIds = EventSquadMember::where('squad_drop_id', $locked->id)
                ->pluck('user_id')
                ->push($locked->leader_user_id)
                ->push($actor->id)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            $conversation = $locked->conversation_id
                ? Conversation::find($locked->conversation_id)
                : null;

            $isNew = false;
            if (! $conversation) {
                $conversation = Conversation::create([
                    'is_group' => true,
                    'name' => "{$locked->name} · Squad",
                    'event_id' => $locked->event_id,
                ]);
                $locked->update(['conversation_id' => $conversation->id]);
                $isNew = true;
            }

            foreach ($memberIds as $uid) {
                $participant = $conversation->participants()->where('user_id', $uid)->first();
                if ($participant) {
                    if ($participant->deleted_at !== null) {
                        $participant->update(['deleted_at' => null]);
                    }
                } else {
                    $conversation->participants()->create([
                        'user_id' => $uid,
                        'role' => $uid === (int) $locked->leader_user_id ? 'admin' : 'member',
                    ]);
                }
            }

            if ($isNew) {
                $eventName = $locked->event?->event_name ?? 'the event';
                $perkSummary = "+{$locked->perk_tokens_per_member} bonus tokens"
                    .($locked->organizer_perk_label ? " + {$locked->organizer_perk_label}" : '');

                Message::create([
                    'conversation_id' => $conversation->id,
                    'sender_id' => $actor->id,
                    'event_id' => $locked->event_id,
                    'type' => 'text',
                    'body' => "Welcome to {$locked->name} ({$locked->code}) for {$eventName}! Once {$locked->target_size} of us lock in tickets, everyone unlocks {$perkSummary}.",
                ]);
            }

            return $conversation;
        });
    }

    /**
     * Send a gentle reminder notification to unpaid ('joined') Squad members before expiry.
     */
    public function nudgeUnpaidMembers(EventSquadDrop $squad, User $actor): int
    {
        if ($squad->isExpired()) {
            throw new RuntimeException('This Squad Drop has already expired.');
        }
        if ($squad->status === EventSquadDrop::STATUS_UNLOCKED) {
            throw new RuntimeException('This Squad Drop is already unlocked!');
        }

        $actorMember = EventSquadMember::where('squad_drop_id', $squad->id)
            ->where('user_id', $actor->id)
            ->first();

        if (! $actorMember && (int) $squad->leader_user_id !== (int) $actor->id) {
            throw new RuntimeException('Only Squad members can nudge this crew.');
        }

        $cooldownHours = max(1, (int) config('marketing.squads.nudge_cooldown_hours', 6));
        $cutoff = now()->subHours($cooldownHours);

        $unpaidMembers = EventSquadMember::where('squad_drop_id', $squad->id)
            ->where('status', EventSquadMember::STATUS_JOINED)
            ->where('user_id', '!=', $actor->id)
            ->where(function ($q) use ($cutoff) {
                $q->whereNull('nudged_at')->orWhere('nudged_at', '<=', $cutoff);
            })
            ->with('user')
            ->get();

        $event = $squad->event;
        $actorName = $actor->first_name ?: $actor->full_name ?: $actor->username ?: 'Your Squad Captain';
        $spotsLeft = max(1, (int) $squad->target_size - (int) $squad->current_paid_count);
        $nudged = 0;

        foreach ($unpaidMembers as $member) {
            if (! $member->user) {
                continue;
            }
            $member->update(['nudged_at' => now()]);
            $nudged++;

            if ($event) {
                Notification::record(
                    'squad_nudge',
                    $member->user,
                    "Lock In for {$squad->name}!",
                    "{$actorName} nudged you: {$spotsLeft} more ticket".($spotsLeft === 1 ? '' : 's')." needed in {$squad->name} for {$event->event_name} to unlock +{$squad->perk_tokens_per_member} tokens!",
                    $event,
                    $actor,
                    $event->activityPreview() + [
                        'squad_code' => $squad->code,
                        'squad_name' => $squad->name,
                    ],
                    'warning'
                );
            }
        }

        return $nudged;
    }

    public function findViewerSquadForEvent(int $eventId, ?User $viewer): ?EventSquadDrop
    {
        if (! $viewer) {
            return null;
        }

        return EventSquadDrop::where('event_id', $eventId)
            ->where(function ($q) {
                $q->where('status', EventSquadDrop::STATUS_UNLOCKED)
                    ->orWhere(function ($open) {
                        $open->where('status', EventSquadDrop::STATUS_OPEN)
                            ->where(function ($exp) {
                                $exp->whereNull('expires_at')->orWhere('expires_at', '>', now());
                            });
                    });
            })
            ->where(function ($q) use ($viewer) {
                $q->where('leader_user_id', $viewer->id)
                    ->orWhereHas('members', fn ($m) => $m->where('user_id', $viewer->id));
            })
            ->with(['leader', 'members.user'])
            ->latest('id')
            ->first();
    }

    private function recalculateAndUnlockLocked(int $squadId): void
    {
        /** @var EventSquadDrop|null $squad */
        $squad = EventSquadDrop::whereKey($squadId)->lockForUpdate()->first();
        if (! $squad) {
            return;
        }

        $paidMembers = EventSquadMember::where('squad_drop_id', $squad->id)
            ->where('status', EventSquadMember::STATUS_PAID)
            ->orderBy('paid_at')
            ->orderBy('id')
            ->with('user')
            ->get();

        $paidCount = $paidMembers->count();
        $squad->current_paid_count = $paidCount;

        if ($paidCount >= (int) $squad->target_size && $squad->status === EventSquadDrop::STATUS_OPEN) {
            $squad->status = EventSquadDrop::STATUS_UNLOCKED;
            $squad->unlocked_at = now();
        }
        $squad->save();

        // Auto-open Squad Huddle chat once at least 2 people have paid/joined on an unlocked squad.
        if ($squad->status !== EventSquadDrop::STATUS_UNLOCKED) {
            return;
        }

        $event = $squad->event;
        $perkTokens = max(0, (int) $squad->perk_tokens_per_member);
        $eligibleRecipients = $paidMembers->take((int) $squad->target_size);

        foreach ($eligibleRecipients as $member) {
            if ($member->perk_awarded_at !== null || ! $member->user) {
                continue;
            }

            // Hard event-level anti-farming check: a user can only earn a Squad Drop unlock perk ONCE per event.
            $alreadyRewardedForEvent = EventSquadMember::where('user_id', $member->user_id)
                ->whereNotNull('perk_awarded_at')
                ->whereHas('squadDrop', fn ($q) => $q->where('event_id', $squad->event_id))
                ->exists();

            if ($alreadyRewardedForEvent) {
                continue;
            }

            if ($perkTokens > 0) {
                RewardService::earn(
                    $member->user,
                    $perkTokens,
                    "Squad Drop unlocked: {$squad->name}",
                    EventSquadDrop::class,
                    (int) $squad->id,
                    'squad_perk_ev:'.$squad->event_id.':'.$member->user_id,
                    ['event_id' => (int) $squad->event_id, 'squad_code' => $squad->code]
                );
                RewardService::recordReputation(
                    $member->user,
                    'squad_drop_unlocked',
                    35,
                    EventSquadDrop::class,
                    (int) $squad->id
                );
            }

            $member->update(['perk_awarded_at' => now()]);

            if ($event) {
                $perkSuffix = $squad->organizer_perk_label
                    ? " + {$squad->organizer_perk_label}"
                    : '';

                Notification::record(
                    'squad_unlocked',
                    $member->user,
                    'Squad Goal Unlocked!',
                    "{$squad->name} hit {$squad->target_size} tickets for {$event->event_name}! You earned +{$perkTokens} bonus reward tokens{$perkSuffix}.",
                    $event,
                    null,
                    $event->activityPreview() + [
                        'squad_code' => $squad->code,
                        'squad_name' => $squad->name,
                        'tokens' => $perkTokens,
                        'organizer_perk_label' => $squad->organizer_perk_label,
                    ],
                    'success'
                );
            }
        }
    }

    private function findActiveMembershipForEvent(int $eventId, int $userId, ?int $excludeSquadId = null): ?EventSquadMember
    {
        return EventSquadMember::with('squadDrop')
            ->where('user_id', $userId)
            ->when($excludeSquadId !== null, fn ($q) => $q->where('squad_drop_id', '!=', $excludeSquadId))
            ->whereHas('squadDrop', function ($q) use ($eventId) {
                $q->where('event_id', $eventId)
                    ->where(function ($status) {
                        $status->where('status', EventSquadDrop::STATUS_UNLOCKED)
                            ->orWhere(function ($open) {
                                $open->where('status', EventSquadDrop::STATUS_OPEN)
                                    ->where(function ($exp) {
                                        $exp->whereNull('expires_at')->orWhere('expires_at', '>', now());
                                    });
                            });
                    });
            })
            ->first();
    }

    /**
     * Find a paid purchase owned by $userId for $eventId that has NOT already been used to claim a squad perk,
     * and still holds at least 1 active ticket (was not completely transferred away).
     */
    private function findEligiblePaidPurchase(int $eventId, int $userId): ?TicketPurchase
    {
        $alreadyRewardedForEvent = EventSquadMember::where('user_id', $userId)
            ->whereNotNull('perk_awarded_at')
            ->whereHas('squadDrop', fn ($q) => $q->where('event_id', $eventId))
            ->exists();

        if ($alreadyRewardedForEvent) {
            return null;
        }

        return TicketPurchase::where('event_id', $eventId)
            ->where('user_id', $userId)
            ->where('status', 'paid')
            ->where('quantity', '>', 0)
            ->latest('id')
            ->first();
    }

    private function syncParticipantIntoSquadChat(EventSquadDrop $squad, int $userId): void
    {
        if (! $squad->conversation_id) {
            return;
        }

        $conversation = Conversation::find($squad->conversation_id);
        if (! $conversation) {
            return;
        }

        $existing = $conversation->participants()->where('user_id', $userId)->first();
        if ($existing) {
            if ($existing->deleted_at !== null) {
                $existing->update(['deleted_at' => null]);
            }
        } else {
            $conversation->participants()->create([
                'user_id' => $userId,
                'role' => $userId === (int) $squad->leader_user_id ? 'admin' : 'member',
            ]);
        }
    }

    private function notifySquadProgress(EventSquadDrop $squad, User $actor, bool $didLockPaidTicket): void
    {
        $event = $squad->event;
        if (! $event) {
            return;
        }

        $actorName = $actor->first_name ?: $actor->full_name ?: $actor->username ?: 'A friend';
        $spotsLeft = max(0, (int) $squad->target_size - (int) $squad->current_paid_count);

        $recipients = EventSquadMember::where('squad_drop_id', $squad->id)
            ->where('user_id', '!=', $actor->id)
            ->when(! $didLockPaidTicket, fn ($q) => $q->where('user_id', $squad->leader_user_id))
            ->with('user')
            ->get();

        $title = $didLockPaidTicket
            ? 'Squad Drop Almost Unlocked!'
            : 'New Member Joined Your Squad';
        $body = $didLockPaidTicket
            ? "{$actorName} locked in a ticket for {$squad->name} ({$squad->current_paid_count}/{$squad->target_size} paid — {$spotsLeft} left to unlock +{$squad->perk_tokens_per_member} tokens)!"
            : "{$actorName} joined {$squad->name} for {$event->event_name}. Once they complete checkout, their ticket counts toward your goal!";

        foreach ($recipients as $member) {
            if (! $member->user) {
                continue;
            }
            Notification::record(
                'squad_progress',
                $member->user,
                $title,
                $body,
                $event,
                $actor,
                $event->activityPreview() + [
                    'squad_code' => $squad->code,
                    'squad_name' => $squad->name,
                    'current_paid_count' => (int) $squad->current_paid_count,
                    'target_size' => (int) $squad->target_size,
                ],
                'info'
            );
        }
    }

    private function uniqueCode(): string
    {
        do {
            $code = 'SQD'.strtoupper(Str::random(6));
        } while (EventSquadDrop::where('code', $code)->exists());

        return $code;
    }
}
