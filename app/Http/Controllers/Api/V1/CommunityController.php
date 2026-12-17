<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\CommunityMemberResource;
use App\Http\Resources\CommunityResource;
use App\Models\CommunityModerationAction;
use App\Models\ConversationParticipant;
use App\Models\Event;
use App\Models\EventCommunity;
use App\Models\Message;
use App\Models\Notification;
use App\Models\Organizer;
use App\Models\OrganizerMember;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Services\EventCommunityService;
use App\Services\RewardEngine;
use App\Support\EventStaff;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Event communities (the Communities tab) and their moderation surfaces.
 *
 * Access is ticket-backed and voluntary: a paid ticket makes someone eligible,
 * nothing adds them automatically, and every action is re-checked here because
 * the client is not trusted with the rules.
 */
class CommunityController extends ApiController
{
    /**
     * GET /api/v1/communities?q=&section=&page=&per_page=
     *
     * Without a section the payload is grouped into upcoming/live/past, which is
     * what the Communities tab renders. With a section it is paginated, so a long
     * history can be browsed without loading everything.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'section' => ['nullable', Rule::in(['upcoming', 'live', 'past'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 20);
        $term = isset($validated['q']) && trim($validated['q']) !== ''
            ? '%'.trim($validated['q']).'%'
            : null;

        $paidEventIds = TicketPurchase::where('user_id', $user->id)
            ->where('status', 'paid')
            ->where('quantity', '>', 0)
            ->pluck('event_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $organizerIds = Organizer::where('user_id', $user->id)
            ->pluck('id')
            ->merge(
                OrganizerMember::where('user_id', $user->id)
                    ->whereIn('role', EventStaff::MANAGER_ROLES)
                    ->pluck('organizer_id')
            )
            ->unique()
            ->values();

        $managedEventIds = $organizerIds->isEmpty()
            ? collect()
            : Event::whereIn('organizer_id', $organizerIds)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

        // Communities for the user's own events should exist even for events that
        // predate this feature; only the user's bounded set is touched.
        $trackedEventIds = $paidEventIds->merge($managedEventIds)->unique()->values();
        $missing = $trackedEventIds->isEmpty()
            ? collect()
            : Event::whereIn('id', $trackedEventIds)->doesntHave('community')->limit(100)->get();

        foreach ($missing as $event) {
            EventCommunityService::ensureForEvent($event, $user);
        }

        $memberConversationIds = ConversationParticipant::where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->whereHas('conversation', fn ($q) => $q->whereNotNull('event_id')->whereNull('match_id'))
            ->pluck('conversation_id');

        $communities = EventCommunity::query()
            ->whereHas('event', function ($q) use ($term) {
                if ($term !== null) {
                    $q->where(function ($inner) use ($term) {
                        $inner->where('event_name', 'like', $term)
                            ->orWhere('location', 'like', $term)
                            ->orWhere('venue', 'like', $term)
                            ->orWhereHas('organizer', fn ($o) => $o->where('business_name', 'like', $term));
                    });
                }
            })
            ->where(function ($q) use ($memberConversationIds, $paidEventIds, $managedEventIds) {
                $q->whereIn('conversation_id', $memberConversationIds->all());

                if ($paidEventIds->isNotEmpty()) {
                    $q->orWhereIn('event_id', $paidEventIds->all());
                }

                if ($managedEventIds->isNotEmpty()) {
                    $q->orWhereIn('event_id', $managedEventIds->all());
                }
            })
            ->with([
                'event.organizer',
                'event.media',
                'conversation.lastMessage.sender',
                'conversation.participants',
            ])
            ->get();

        $communities = $communities
            ->sortByDesc(fn (EventCommunity $community) => optional($community->conversation?->lastMessage)->created_at ?? $community->created_at)
            ->values();

        $conversationIds = $communities->pluck('conversation_id')->filter()->unique()->values();

        $memberCounts = $conversationIds->isEmpty()
            ? collect()
            : ConversationParticipant::whereIn('conversation_id', $conversationIds)
                ->whereNull('deleted_at')
                ->whereNull('banned_at')
                ->selectRaw('conversation_id, COUNT(*) as aggregate')
                ->groupBy('conversation_id')
                ->pluck('aggregate', 'conversation_id');

        $unreadCounts = $conversationIds->isEmpty()
            ? collect()
            : DB::table('messages')
                ->leftJoin('message_reads', function ($join) use ($user) {
                    $join->on('message_reads.message_id', '=', 'messages.id')
                        ->where('message_reads.user_id', '=', $user->id);
                })
                ->whereIn('messages.conversation_id', $conversationIds)
                ->whereNull('messages.deleted_at')
                ->where('messages.sender_id', '!=', $user->id)
                ->whereNull('message_reads.id')
                ->selectRaw('messages.conversation_id as aggregate_key, COUNT(*) as aggregate')
                ->groupBy('messages.conversation_id')
                ->pluck('aggregate', 'aggregate_key');

        $groups = ['upcoming' => [], 'live' => [], 'past' => []];

        foreach ($communities as $community) {
            $participant = $community->conversation?->participants
                ?->firstWhere('user_id', $user->id);

            $isMember = $participant !== null && $participant->deleted_at === null && $participant->banned_at === null;
            $isOrganizer = $community->event !== null && EventStaff::canManage($community->event, $user);
            $eligible = $isOrganizer || $paidEventIds->contains((int) $community->event_id) || $managedEventIds->contains((int) $community->event_id);

            $conversationId = (int) $community->conversation_id;
            $status = $community->status();
            $groupKey = $status === 'ended' ? 'past' : $status;

            $groups[$groupKey][] = CommunityResource::one($community, $user, [
                'participant' => $participant,
                'member_count' => (int) ($memberCounts[$conversationId] ?? 0),
                'unread_count' => $isMember || $isOrganizer ? (int) ($unreadCounts[$conversationId] ?? 0) : 0,
                'eligible' => $eligible,
            ]);
        }

        if (! empty($validated['section'])) {
            $sectionKey = $validated['section'];
            $items = $groups[$sectionKey];
            $page = (int) ($validated['page'] ?? 1);
            $total = count($items);

            return $this->paged(
                new \Illuminate\Pagination\LengthAwarePaginator(
                    array_slice($items, ($page - 1) * $perPage, $perPage),
                    $total,
                    $perPage,
                    $page
                ),
                'Communities retrieved successfully.',
                ['communities' => array_slice($items, ($page - 1) * $perPage, $perPage)]
            );
        }

        $counts = [
            'upcoming' => count($groups['upcoming']),
            'live' => count($groups['live']),
            'past' => count($groups['past']),
        ];

        return $this->ok('Communities retrieved successfully.', [
            'upcoming' => array_slice($groups['upcoming'], 0, $perPage),
            'live' => array_slice($groups['live'], 0, $perPage),
            'past' => array_slice($groups['past'], 0, $perPage),
            'counts' => $counts,
            'has_more' => [
                'upcoming' => $counts['upcoming'] > $perPage,
                'live' => $counts['live'] > $perPage,
                'past' => $counts['past'] > $perPage,
            ],
        ]);
    }

    /**
     * GET /api/v1/events/{event}/community
     */
    public function forEvent(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $community = $this->communityFor($event, $user, ensureWhenEligible: true);

        if ($community === null) {
            return $this->ok('This event does not have a community yet.', [
                'community' => null,
                'eligible' => false,
                'is_organizer' => EventStaff::canManage($event, $user),
            ]);
        }

        $community->load(['event.organizer', 'event.media', 'conversation.lastMessage.sender', 'conversation.participants']);
        $participant = $this->participant($community, $user);

        return $this->ok('Community retrieved successfully.', [
            'community' => CommunityResource::one($community, $user, [
                'participant' => $participant,
                'resolve_refusal' => true,
            ]),
        ]);
    }

    /**
     * POST /api/v1/events/{event}/community/join
     */
    public function join(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $community = $this->communityFor($event, $user, ensureWhenEligible: true);

        if ($community === null) {
            return response()->json([
                'success' => false,
                'message' => 'This event does not have a community yet.',
                'errors' => [],
            ], 404);
        }

        $result = EventCommunityService::join($community, $user);

        if (! $result['joined']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
                'errors' => [],
            ], 403);
        }

        RewardEngine::evaluateCommunityJoin($user, $community);

        $community->load(['event.organizer', 'event.media', 'conversation.lastMessage.sender', 'conversation.participants']);

        return $this->ok('You joined the community.', [
            'community' => CommunityResource::one($community, $user, [
                'participant' => $result['participant'],
                'resolve_refusal' => true,
            ]),
        ]);
    }

    /**
     * DELETE /api/v1/events/{event}/community/leave
     */
    public function leave(Request $request, Event $event): JsonResponse
    {
        $community = $this->communityFor($event, $request->user());

        if ($community === null) {
            return $this->ok('You are not in this community.');
        }

        EventCommunityService::leave($community, $request->user());

        return $this->ok('You left the community.');
    }

    /**
     * GET /api/v1/events/{event}/community/members?include_banned=
     */
    public function members(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $community = $this->communityFor($event, $user);

        if ($community === null) {
            return $this->ok('Community members retrieved successfully.', ['members' => []]);
        }

        $isManager = EventCommunityService::isManager($community, $user);
        $this->abortUnless(EventCommunityService::isMember($community, $user) || $isManager, 'Join the community to see its members.');

        if ($community->conversation_id === null) {
            return $this->ok('Community members retrieved successfully.', ['members' => []]);
        }

        $validated = $request->validate([
            'include_banned' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $includeBanned = $isManager && (bool) ($validated['include_banned'] ?? false);

        $members = ConversationParticipant::where('conversation_id', $community->conversation_id)
            ->whereNull('deleted_at')
            ->when(! $includeBanned, fn ($q) => $q->whereNull('banned_at'))
            ->with('user')
            ->orderByRaw("CASE WHEN role = 'admin' THEN 0 ELSE 1 END")
            ->orderBy('joined_at')
            ->paginate((int) ($validated['per_page'] ?? 50));

        return $this->paged($members, 'Community members retrieved successfully.', [
            'members' => CommunityMemberResource::many($members->items(), $community, $user),
            'member_count' => EventCommunityService::memberCount($community),
        ]);
    }

    /**
     * PUT /api/v1/events/{event}/community/settings
     */
    public function updateSettings(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $community = $this->communityFor($event, $user, ensureWhenEligible: true);

        if ($community === null) {
            return response()->json([
                'success' => false,
                'message' => 'This event does not have a community yet.',
                'errors' => [],
            ], 404);
        }

        $this->abortUnless(EventCommunityService::isOrganizer($community, $user), 'Only the organiser can change community settings.');

        $validated = $request->validate([
            'is_enabled' => ['sometimes', 'boolean'],
            'announcement_only' => ['sometimes', 'boolean'],
            'archived' => ['sometimes', 'boolean'],
            'open_at' => ['nullable', 'date'],
            'close_at' => ['nullable', 'date'],
            'eligible_ticket_types' => ['nullable', 'array'],
            'eligible_ticket_types.*' => ['string', Rule::in(['regular', 'vip', 'vvip'])],
        ]);

        $attributes = [];

        foreach (['is_enabled', 'announcement_only'] as $key) {
            if ($request->has($key)) {
                $attributes[$key] = (bool) $validated[$key];
            }
        }

        if ($request->has('open_at')) {
            $attributes['open_at'] = $validated['open_at'] ?? null;
        }

        if ($request->has('close_at')) {
            $attributes['close_at'] = $validated['close_at'] ?? null;
        }

        if ($request->has('eligible_ticket_types')) {
            $attributes['eligible_ticket_types'] = $validated['eligible_ticket_types'] ?? null;
        }

        if ($request->has('archived')) {
            $attributes['archived_at'] = $validated['archived'] ? now() : null;
        }

        if (isset($attributes['open_at'], $attributes['close_at'])
            && $attributes['open_at'] !== null
            && $attributes['close_at'] !== null
            && strtotime((string) $attributes['close_at']) < strtotime((string) $attributes['open_at'])) {
            return $this->failValidation('close_at must be after open_at.');
        }

        $community = EventCommunityService::updateSettings($community, $attributes);
        $community->load(['event.organizer', 'event.media', 'conversation.lastMessage.sender']);

        return $this->ok('Community settings saved.', [
            'community' => CommunityResource::one($community, $user, [
                'participant' => $this->participant($community, $user),
                'resolve_refusal' => true,
            ]),
        ]);
    }

    /**
     * POST /api/v1/events/{event}/community/mute  { muted, hours? }
     */
    public function mute(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $community = $this->communityFor($event, $user);

        if ($community === null) {
            return response()->json([
                'success' => false,
                'message' => 'You are not in this community.',
                'errors' => [],
            ], 404);
        }

        $validated = $request->validate([
            'muted' => ['required', 'boolean'],
            'hours' => ['nullable', 'integer', 'min:1', 'max:8760'],
        ]);

        $participant = $this->participant($community, $user);

        if ($participant === null || $participant->deleted_at !== null || $participant->banned_at !== null) {
            return response()->json([
                'success' => false,
                'message' => 'Join the community before changing notification settings.',
                'errors' => [],
            ], 403);
        }

        $participant->muted_until = $validated['muted']
            ? now()->addHours((int) ($validated['hours'] ?? 24 * 365))
            : null;
        $participant->save();

        return $this->ok($validated['muted'] ? 'Community muted.' : 'Community unmuted.', [
            'muted' => (bool) $validated['muted'],
            'muted_until' => optional($participant->muted_until)->toIso8601String(),
        ]);
    }

    /**
     * POST /api/v1/events/{event}/community/members/{user}/remove
     */
    public function removeMember(Request $request, Event $event, User $user): JsonResponse
    {
        return $this->moderateMember($request, $event, $user, CommunityModerationAction::REMOVE_MEMBER);
    }

    /**
     * POST /api/v1/events/{event}/community/members/{user}/ban
     */
    public function banMember(Request $request, Event $event, User $user): JsonResponse
    {
        return $this->moderateMember($request, $event, $user, CommunityModerationAction::BAN_MEMBER);
    }

    /**
     * DELETE /api/v1/events/{event}/community/members/{user}/ban
     */
    public function unbanMember(Request $request, Event $event, User $user): JsonResponse
    {
        $community = $this->communityFor($event, $request->user());
        $this->abortUnless($community !== null && EventCommunityService::isManager($community, $request->user()), 'Only community managers can do that.');

        if (EventCommunityService::isManager($community, $user)) {
            return response()->json(['success' => false, 'message' => 'Community managers cannot be unbanned here.', 'errors' => []], 403);
        }

        EventCommunityService::unban($community, $user);

        CommunityModerationAction::create([
            'community_id' => $community->id,
            'actor_id' => $request->user()->id,
            'target_user_id' => $user->id,
            'action' => CommunityModerationAction::UNBAN_MEMBER,
            'reason' => $request->input('reason'),
        ]);

        return $this->ok('Member reinstated.');
    }

    /**
     * DELETE /api/v1/events/{event}/community/messages/{message}
     */
    public function removeMessage(Request $request, Event $event, Message $message): JsonResponse
    {
        $user = $request->user();
        $community = $this->communityFor($event, $user);

        $this->abortUnless($community !== null, 'This event does not have a community.');
        $this->abortUnless(EventCommunityService::isManager($community, $user), 'Only community managers can remove messages.');
        $this->abortUnless((int) $message->conversation_id === (int) $community->conversation_id, 'That message does not belong to this community.');

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:280'],
        ]);

        $message->delete();

        CommunityModerationAction::create([
            'community_id' => $community->id,
            'actor_id' => $user->id,
            'target_user_id' => $message->sender_id,
            'message_id' => $message->id,
            'action' => CommunityModerationAction::REMOVE_MESSAGE,
            'reason' => $validated['reason'] ?? null,
        ]);

        return $this->ok('Message removed.');
    }

    /**
     * GET /api/v1/events/{event}/community/reports
     */
    public function reports(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $community = $this->communityFor($event, $user);

        $this->abortUnless($community !== null, 'This event does not have a community.');
        $this->abortUnless(EventCommunityService::isManager($community, $user), 'Only community managers can review reports.');

        $perPage = (int) ($request->integer('per_page', 30) ?: 30);

        $reports = DB::table('user_reports')
            ->join('messages', 'messages.id', '=', 'user_reports.message_id')
            ->where('messages.conversation_id', $community->conversation_id)
            ->where('user_reports.status', 'open')
            ->select([
                'user_reports.id',
                'user_reports.reporter_id',
                'user_reports.message_id',
                'user_reports.reason',
                'user_reports.created_at',
                'messages.body as message_body',
                'messages.type as message_type',
                'messages.sender_id as message_sender_id',
            ])
            ->orderByDesc('user_reports.id')
            ->paginate($perPage);

        $users = User::whereIn('id', $reports->getCollection()->flatMap(fn ($row) => [$row->reporter_id, $row->message_sender_id])->unique()->filter())
            ->get()
            ->keyBy('id');

        $items = $reports->getCollection()->map(function ($row) use ($users) {
            return [
                'id' => (int) $row->id,
                'reason' => $row->reason,
                'created_at' => $row->created_at,
                'message' => [
                    'id' => (int) $row->message_id,
                    'type' => $row->message_type,
                    'excerpt' => mb_substr((string) ($row->message_body ?? ''), 0, 160),
                ],
                'reporter' => \App\Http\Resources\UserResource::public($users->get($row->reporter_id)),
                'author' => \App\Http\Resources\UserResource::public($users->get($row->message_sender_id)),
            ];
        })->values();

        return $this->paged($reports, 'Community reports retrieved successfully.', [
            'reports' => $items,
        ]);
    }

    /**
     * POST /api/v1/events/{event}/community/reports/{report}/dismiss
     */
    public function dismissReport(Request $request, Event $event, int $report): JsonResponse
    {
        $user = $request->user();
        $community = $this->communityFor($event, $user);

        $this->abortUnless($community !== null, 'This event does not have a community.');
        $this->abortUnless(EventCommunityService::isManager($community, $user), 'Only community managers can review reports.');

        $row = DB::table('user_reports')->where('id', $report)->first();

        $this->abortUnless($row !== null, 'That report does not exist.');

        if ($row->message_id !== null) {
            $belongs = Message::withTrashed()
                ->whereKey($row->message_id)
                ->where('conversation_id', $community->conversation_id)
                ->exists();

            $this->abortUnless($belongs, 'That report does not belong to this community.');
        }

        DB::table('user_reports')->where('id', $report)->update([
            'status' => 'dismissed',
            'updated_at' => now(),
        ]);

        CommunityModerationAction::create([
            'community_id' => $community->id,
            'actor_id' => $user->id,
            'message_id' => $row->message_id,
            'action' => CommunityModerationAction::DISMISS_REPORT,
            'reason' => $request->input('reason'),
            'metadata' => ['report_id' => (int) $report],
        ]);

        return $this->ok('Report dismissed.');
    }

    private function moderateMember(Request $request, Event $event, User $target, string $action): JsonResponse
    {
        $actor = $request->user();
        $community = $this->communityFor($event, $actor);

        $this->abortUnless($community !== null, 'This event does not have a community.');
        $this->abortUnless(EventCommunityService::isManager($community, $actor), 'Only community managers can do that.');

        if ((int) $target->id === (int) $actor->id) {
            return response()->json(['success' => false, 'message' => 'Use Leave to exit the community.', 'errors' => []], 422);
        }

        $this->abortUnless(! EventCommunityService::isManager($community, $target), 'Community managers cannot be removed here.');

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:280'],
        ]);

        if ($action === CommunityModerationAction::BAN_MEMBER) {
            EventCommunityService::ban($community, $target, $actor, $validated['reason'] ?? null);
        } else {
            $participant = $this->participant($community, $target);

            if ($participant === null) {
                return response()->json(['success' => false, 'message' => 'That user is not a member.', 'errors' => []], 404);
            }

            $participant->deleted_at = now();
            $participant->save();
        }

        CommunityModerationAction::create([
            'community_id' => $community->id,
            'actor_id' => $actor->id,
            'target_user_id' => $target->id,
            'action' => $action,
            'reason' => $validated['reason'] ?? null,
        ]);

        Notification::record(
            'system',
            $target,
            'Community access changed',
            $action === CommunityModerationAction::BAN_MEMBER
                ? 'You were removed and banned from the '.$community->name().'.'
                : 'You were removed from the '.$community->name().'.',
            $event,
            $actor,
            ['community_id' => (int) $community->id, 'event_id' => (int) $event->id]
        );

        return $this->ok($action === CommunityModerationAction::BAN_MEMBER ? 'Member banned.' : 'Member removed.');
    }

    private function communityFor(Event $event, User $user, bool $ensureWhenEligible = false): ?EventCommunity
    {
        $community = EventCommunityService::forEvent($event);

        if ($community !== null) {
            return $community;
        }

        if (! $ensureWhenEligible) {
            return null;
        }

        $eligible = EventStaff::canManage($event, $user)
            || EventCommunityService::paidTicketType($user, $event) !== null;

        return $eligible ? EventCommunityService::ensureForEvent($event, $user) : null;
    }

    private function participant(EventCommunity $community, User $user): ?ConversationParticipant
    {
        return EventCommunityService::participant($community, $user);
    }

    private function failValidation(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [],
        ], 422);
    }
}
