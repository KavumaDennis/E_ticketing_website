<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\EventResource;
use App\Http\Resources\UserResource;
use App\Models\Event;
use App\Models\EventSquadDrop;
use App\Services\Marketing\AttributionService;
use App\Services\Marketing\SquadDropService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class SquadDropController extends ApiController
{
    public function __construct(
        private readonly SquadDropService $squads,
        private readonly AttributionService $attribution
    ) {
    }

    /**
     * GET /api/v1/events/{event}/squads
     */
    public function index(Request $request, Event $event): JsonResponse
    {
        $viewer = $request->user();
        $campaign = $this->attribution->campaignFor($event);

        // Lazily mark any past-due open squads as expired so active counts stay accurate.
        EventSquadDrop::where('event_id', $event->id)
            ->where('status', EventSquadDrop::STATUS_OPEN)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => EventSquadDrop::STATUS_EXPIRED]);

        $squads = EventSquadDrop::where('event_id', $event->id)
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
                $q->where('visibility', EventSquadDrop::VISIBILITY_OPEN_CREW)
                    ->orWhereNull('visibility');
                if ($viewer) {
                    $q->orWhere('leader_user_id', $viewer->id)
                        ->orWhereHas('members', fn ($m) => $m->where('user_id', $viewer->id));
                }
            })
            ->with(['leader', 'members.user'])
            ->latest('id')
            ->limit(25)
            ->get();

        // Float the viewer's own Squad to the top so their crew progress is immediately visible.
        if ($viewer) {
            $squads = $squads->sortByDesc(function (EventSquadDrop $s) use ($viewer) {
                $mine = (int) $s->leader_user_id === (int) $viewer->id
                    || $s->members->contains(fn ($m) => (int) $m->user_id === (int) $viewer->id);

                return ($mine ? 1000000 : 0) + (int) $s->id;
            })->values();
        }

        $mySquadModel = $this->squads->findViewerSquadForEvent((int) $event->id, $viewer);

        return $this->ok('Event Squad Drops retrieved.', [
            'squads' => $squads->map(fn (EventSquadDrop $s) => $this->serializeSquad($s, $viewer))->values(),
            'my_squad' => $mySquadModel ? $this->serializeSquad($mySquadModel, $viewer) : null,
            'config' => [
                'squads_enabled' => (bool) ($campaign->is_enabled && ($campaign->squads_enabled ?? true)),
                'min_size' => max((int) config('marketing.squads.min_size', 3), (int) ($campaign->squad_min_size ?: 3)),
                'max_size' => (int) config('marketing.squads.max_size', 10),
                'perk_tokens_per_member' => $campaign->squad_perk_tokens !== null
                    ? (int) $campaign->squad_perk_tokens
                    : (int) config('marketing.squads.default_perk_tokens_per_member', 1500),
                'full_checkin_bonus_tokens' => (int) config('marketing.squads.full_checkin_bonus_tokens', 500),
                'organizer_perk_label' => $campaign->squad_organizer_perk_label,
                'expires_hours' => (int) config('marketing.squads.default_expires_hours', 72),
            ],
        ]);
    }

    /**
     * POST /api/v1/events/{event}/squads
     */
    public function store(Request $request, Event $event): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'nullable|string|max:100',
            'target_size' => 'nullable|integer|min:3|max:10',
            'visibility' => 'nullable|in:open_crew,friends_only',
        ]);

        try {
            $squad = $this->squads->createSquad(
                $event,
                $request->user(),
                (string) ($validated['name'] ?? ''),
                (int) ($validated['target_size'] ?? 4),
                (string) ($validated['visibility'] ?? EventSquadDrop::VISIBILITY_OPEN_CREW)
            );
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), [], 422);
        }

        return $this->ok('Squad Drop created! Invite your crew to unlock bonus tokens.', [
            'squad' => $this->serializeSquad($squad, $request->user()),
        ], 201);
    }

    /**
     * GET /api/v1/squads/{code}
     */
    public function show(Request $request, string $code): JsonResponse
    {
        $squad = EventSquadDrop::where('code', strtoupper(trim($code)))
            ->with(['event.organizer', 'event.media', 'leader', 'members.user'])
            ->firstOrFail();

        return $this->ok('Squad Drop retrieved.', [
            'squad' => $this->serializeSquad($squad, $request->user()),
            'event' => EventResource::one($squad->event, $request->user()),
        ]);
    }

    /**
     * POST /api/v1/squads/{code}/join
     */
    public function join(Request $request, string $code): JsonResponse
    {
        $squad = EventSquadDrop::where('code', strtoupper(trim($code)))
            ->with(['event.organizer', 'event.media', 'leader'])
            ->firstOrFail();

        try {
            $member = $this->squads->joinSquad($squad, $request->user());
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), [], 422);
        }

        $squad->refresh()->load(['event.organizer', 'event.media', 'leader', 'members.user']);

        return $this->ok('Joined Squad Drop! Complete your ticket checkout to count toward the Squad goal.', [
            'squad' => $this->serializeSquad($squad, $request->user()),
            'event' => $squad->event ? EventResource::one($squad->event, $request->user()) : null,
            'checkout_context' => [
                'event_id' => (int) $squad->event_id,
                'event_name' => $squad->event?->event_name,
                'squad_code' => $squad->code,
                'referral_code' => $squad->leader ? $squad->leader->ensureReferralCode() : null,
                'already_paid' => $member->status === 'paid',
            ],
        ]);
    }

    /**
     * POST /api/v1/squads/{code}/chat
     * Opens or creates the dedicated Squad Huddle group chat for squadmates.
     */
    public function openChat(Request $request, string $code): JsonResponse
    {
        $squad = EventSquadDrop::where('code', strtoupper(trim($code)))
            ->with(['event', 'leader'])
            ->firstOrFail();

        try {
            $conversation = $this->squads->ensureConversation($squad, $request->user());
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), [], 422);
        }

        $conversation->loadMissing([
            'event',
            'participants' => fn ($q) => $q->whereNull('deleted_at'),
            'participants.user',
            'lastMessage.sender',
        ]);

        return $this->ok('Squad Huddle chat ready.', [
            'conversation_id' => (int) $conversation->id,
            'conversation' => ConversationResource::one($conversation, $request->user()),
        ]);
    }

    /**
     * POST /api/v1/squads/{code}/nudge
     * Gently notifies unpaid ('joined') squadmates before the Squad Drop timer expires.
     */
    public function nudge(Request $request, string $code): JsonResponse
    {
        $squad = EventSquadDrop::where('code', strtoupper(trim($code)))
            ->with(['event', 'leader'])
            ->firstOrFail();

        try {
            $nudgedCount = $this->squads->nudgeUnpaidMembers($squad, $request->user());
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), [], 422);
        }

        return $this->ok(
            $nudgedCount > 0
                ? "Nudged {$nudgedCount} unpaid squadmate".($nudgedCount === 1 ? '' : 's').'!'
                : 'All unpaid squadmates were already nudged recently.',
            ['nudged_count' => $nudgedCount]
        );
    }

    public function serializeSquad(EventSquadDrop $squad, $viewer = null): array
    {
        $leaderCode = $squad->leader ? $squad->leader->ensureReferralCode() : null;
        $members = $squad->relationLoaded('members') ? $squad->members : $squad->members()->with('user')->get();
        $isLeader = $viewer ? (int) $squad->leader_user_id === (int) $viewer->id : false;
        $isMember = $viewer ? ($isLeader || $members->contains(fn ($m) => (int) $m->user_id === (int) $viewer->id)) : false;
        $viewerPaid = $viewer ? $members->contains(fn ($m) => (int) $m->user_id === (int) $viewer->id && $m->status === 'paid') : false;
        $checkedInCount = $members->where('status', 'paid')->whereNotNull('checked_in_at')->count();
        $unpaidMemberCount = $members->where('status', 'joined')->count();

        $query = http_build_query(array_filter([
            'ref' => $leaderCode,
            'squad' => $squad->code,
        ]));

        return [
            'id' => (int) $squad->id,
            'code' => $squad->code,
            'event_id' => (int) $squad->event_id,
            'name' => $squad->name,
            'visibility' => $squad->visibility ?: EventSquadDrop::VISIBILITY_OPEN_CREW,
            'target_size' => (int) $squad->target_size,
            'current_paid_count' => (int) $squad->current_paid_count,
            'checked_in_count' => (int) $checkedInCount,
            'unpaid_member_count' => (int) $unpaidMemberCount,
            'spots_left' => max(0, (int) $squad->target_size - (int) $squad->current_paid_count),
            'perk_type' => $squad->perk_type,
            'perk_tokens_per_member' => (int) $squad->perk_tokens_per_member,
            'full_checkin_bonus_tokens' => (int) config('marketing.squads.full_checkin_bonus_tokens', 500),
            'organizer_perk_label' => $squad->organizer_perk_label,
            'conversation_id' => $squad->conversation_id ? (int) $squad->conversation_id : null,
            'status' => $squad->isExpired() ? EventSquadDrop::STATUS_EXPIRED : $squad->status,
            'expires_at' => optional($squad->expires_at)->toIso8601String(),
            'unlocked_at' => optional($squad->unlocked_at)->toIso8601String(),
            'full_checkin_bonus_awarded_at' => optional($squad->full_checkin_bonus_awarded_at)->toIso8601String(),
            'share_url' => url('/e/'.$squad->event_id.($query ? '?'.$query : '')),
            'deep_link' => 'akavaako://event/'.$squad->event_id.($query ? '?'.$query : ''),
            'leader_referral_code' => $leaderCode,
            'leader' => UserResource::public($squad->leader),
            'is_leader' => $isLeader,
            'is_member' => $isMember,
            'viewer_paid' => $viewerPaid,
            'members' => $members->map(fn ($m) => [
                'id' => (int) $m->id,
                'status' => $m->status,
                'paid_at' => optional($m->paid_at)->toIso8601String(),
                'checked_in_at' => optional($m->checked_in_at)->toIso8601String(),
                'user' => UserResource::public($m->user),
            ])->values(),
        ];
    }
}
