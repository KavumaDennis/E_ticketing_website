<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\UserResource;
use App\Models\DailyPlan;
use App\Models\DailyPlanInvitation;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DailyPlanController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $viewer = $request->user();

        $query = DailyPlan::with(['event', 'place', 'user', 'invitations.user']);

        $scope = (string) $request->input('scope', 'own');

        if ($scope === 'invited') {
            // Plans other people invited the viewer to, with their own answer still visible.
            $query->where('user_id', '!=', $viewer->id)
                ->whereHas('invitations', fn ($q) => $q->where('user_id', $viewer->id));
        } elseif ($scope === 'friends') {
            // Everything a timeline of other people may show: visible, not hidden, not authored by the viewer.
            $query->where('user_id', '!=', $viewer->id)
                ->where('hidden', false)
                ->where($this->visibilityFilter($viewer));
        } elseif ($request->filled('user_id') && (int) $request->input('user_id') !== (int) $viewer->id) {
            $ownerId = (int) $request->input('user_id');
            $query->where('user_id', $ownerId)
                ->where('hidden', false)
                ->where($this->visibilityFilter($viewer));
        } else {
            $query->where('user_id', $viewer->id);
        }

        if ($request->filled('date')) {
            $query->whereDate('starts_at', (string) $request->input('date'));
        }

        // upcoming / previous relative to now; plans without a date are always kept.
        if ($request->input('window') === 'upcoming') {
            $query->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '>=', now()));
        } elseif ($request->input('window') === 'previous') {
            $query->whereNotNull('starts_at')->where('starts_at', '<', now());
        }

        $plans = $query->orderBy('sort_order')->orderBy('starts_at')->get();

        return $this->ok('Daily plans retrieved.', [
            'plans' => $plans->map(fn (DailyPlan $plan) => $this->shape($plan, $viewer))->values(),
        ]);
    }

    public function show(Request $request, DailyPlan $dailyPlan): JsonResponse
    {
        $viewer = $request->user();
        $this->abortUnless($this->canSee($dailyPlan, $viewer), 'This plan is not visible to you.');

        $dailyPlan->load(['event', 'place', 'user', 'invitations.user']);

        return $this->ok('Plan retrieved.', [
            'plan' => $this->shape($dailyPlan, $viewer, true),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'subtitle' => 'nullable|string|max:500',
            'description' => 'nullable|string|max:2000',
            'location' => 'nullable|string|max:255',
            'starts_at' => 'nullable|date',
            'kind' => 'nullable|in:event,venue',
            'event_id' => 'nullable|integer|exists:events,id',
            'place_id' => 'nullable|integer|exists:places,id',
            'visibility' => 'nullable|in:' . implode(',', DailyPlan::VISIBILITIES),
            'invite_friends' => 'nullable|array',
            'invite_friends.*' => 'integer|exists:users,id',
        ]);

        $maxOrder = DailyPlan::where('user_id', $request->user()->id)->max('sort_order') ?? 0;

        $plan = DailyPlan::create([
            'user_id' => $request->user()->id,
            'title' => $validated['title'],
            'subtitle' => $validated['subtitle'] ?? null,
            'description' => $validated['description'] ?? null,
            'location' => $validated['location'] ?? null,
            'starts_at' => $validated['starts_at'] ?? null,
            'kind' => $validated['kind'] ?? 'venue',
            'event_id' => $validated['event_id'] ?? null,
            'place_id' => $validated['place_id'] ?? null,
            'visibility' => $validated['visibility'] ?? 'only_me',
            'sort_order' => $maxOrder + 1,
        ]);

        $invited = $this->acceptableFriendIds($request, $validated['invite_friends'] ?? []);

        foreach ($invited as $friendId) {
            DailyPlanInvitation::updateOrCreate(
                ['daily_plan_id' => $plan->id, 'user_id' => $friendId],
                ['invited_by' => $request->user()->id, 'status' => 'pending']
            );
        }

        $this->notifyInvited($plan, $request->user(), $invited);

        return $this->ok('Plan created.', [
            'plan' => $this->shape($plan->load(['event', 'place', 'user', 'invitations.user']), $request->user()),
        ], 201);
    }

    public function update(Request $request, DailyPlan $dailyPlan): JsonResponse
    {
        $this->abortUnless(
            (int) $dailyPlan->user_id === (int) $request->user()->id,
            'You may only edit your own plans.'
        );

        $validated = $request->validate([
            'title' => 'sometimes|string|max:255',
            'subtitle' => 'nullable|string|max:500',
            'description' => 'nullable|string|max:2000',
            'location' => 'nullable|string|max:255',
            'starts_at' => 'nullable|date',
            'kind' => 'sometimes|in:event,venue',
            'event_id' => 'nullable|integer|exists:events,id',
            'place_id' => 'nullable|integer|exists:places,id',
            'visibility' => 'sometimes|in:' . implode(',', DailyPlan::VISIBILITIES),
            'hidden' => 'sometimes|boolean',
        ]);

        $dailyPlan->update($validated);

        return $this->ok('Plan updated.', [
            'plan' => $this->shape($dailyPlan->fresh(['event', 'place', 'user', 'invitations.user']), $request->user()),
        ]);
    }

    public function destroy(Request $request, DailyPlan $dailyPlan): JsonResponse
    {
        $this->abortUnless(
            (int) $dailyPlan->user_id === (int) $request->user()->id,
            'You may only delete your own plans.'
        );

        $dailyPlan->delete();

        return $this->noContent();
    }

    public function reorder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ordered_ids' => 'required|array|min:1',
            'ordered_ids.*' => 'integer',
        ]);

        $plans = DailyPlan::where('user_id', $request->user()->id)
            ->whereIn('id', $validated['ordered_ids'])
            ->get()
            ->keyBy('id');

        foreach (array_values($validated['ordered_ids']) as $index => $id) {
            if (isset($plans[$id])) {
                $plans[$id]->update(['sort_order' => $index]);
            }
        }

        return $this->ok('Plans reordered.');
    }

    /**
     * POST /api/v1/daily-plans/{dailyPlan}/invitations  { user_ids: [] }
     *
     * Only friends (mutual user_follows) may be invited — a plan cannot be used to
     * pull an arbitrary account into somebody's schedule.
     */
    public function invite(Request $request, DailyPlan $dailyPlan): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless((int) $dailyPlan->user_id === (int) $user->id, 'You may only invite to your own plans.');

        $validated = $request->validate([
            'user_ids' => 'required|array|min:1|max:50',
            'user_ids.*' => 'integer|exists:users,id',
        ]);

        $invited = $this->acceptableFriendIds($request, $validated['user_ids']);
        $rejected = array_values(array_diff(array_map('intval', $validated['user_ids']), $invited));

        foreach ($invited as $friendId) {
            DailyPlanInvitation::updateOrCreate(
                ['daily_plan_id' => $dailyPlan->id, 'user_id' => $friendId],
                ['invited_by' => $user->id, 'status' => 'pending']
            );
        }

        $this->notifyInvited($dailyPlan, $user, $invited);

        $dailyPlan->load(['event', 'place', 'user', 'invitations.user']);

        return $this->ok('Invitations sent.', [
            'plan' => $this->shape($dailyPlan, $user),
            'invited' => $invited,
            'rejected' => $rejected,
        ]);
    }

    /**
     * GET /api/v1/daily-plans/{dailyPlan}/invitations
     */
    public function invitations(Request $request, DailyPlan $dailyPlan): JsonResponse
    {
        $viewer = $request->user();
        $this->abortUnless($this->canSee($dailyPlan, $viewer), 'This plan is not visible to you.');

        $rows = $dailyPlan->invitations()->with('user')->orderByDesc('id')->get();

        return $this->ok('Invitations retrieved.', [
            'invitations' => $rows->map(fn (DailyPlanInvitation $i) => [
                'id' => $i->id,
                'status' => $i->status,
                'user' => UserResource::public($i->user),
                'invited_by' => (int) $i->invited_by,
                'responded_at' => optional($i->updated_at)->toIso8601String(),
            ])->values(),
        ]);
    }

    /**
     * POST /api/v1/daily-plan-invitations/{invitation}  { status: accepted|declined }
     */
    public function respond(Request $request, DailyPlanInvitation $invitation): JsonResponse
    {
        $viewer = $request->user();
        $this->abortUnless((int) $invitation->user_id === (int) $viewer->id, 'Only the invited user can answer.');

        $validated = $request->validate([
            'status' => ['required', Rule::in(['accepted', 'declined'])],
        ]);

        $invitation->update(['status' => $validated['status']]);

        $plan = $invitation->plan;
        $answerer = $invitation->user;

        if ($plan && $answerer && (int) $plan->user_id !== (int) $viewer->id) {
            Notification::record(
                'plan_response',
                $plan->user,
                'Invitation answered',
                trim(($answerer->first_name ?? '').' '.($answerer->last_name ?? ''))
                    .' '.($validated['status'] === 'accepted' ? "is going to {$plan->title}." : "can't make it to {$plan->title}."),
                $plan,
                $answerer,
                [
                    'plan_id' => (int) $plan->id,
                    'plan_title' => $plan->title,
                    'status' => $validated['status'],
                    'starts_at' => optional($plan->starts_at)->toIso8601String(),
                ],
                $validated['status'] === 'accepted' ? 'success' : 'info'
            );
        }

        return $this->ok('Invitation updated.', [
            'invitation' => [
                'id' => $invitation->id,
                'daily_plan_id' => (int) $invitation->daily_plan_id,
                'status' => $invitation->status,
            ],
        ]);
    }

    /**
     * DELETE /api/v1/daily-plan-invitations/{invitation} — the owner revokes an ask.
     */
    public function revoke(Request $request, DailyPlanInvitation $invitation): JsonResponse
    {
        $viewer = $request->user();
        $this->abortUnless(
            (int) $invitation->invited_by === (int) $viewer->id || (int) $invitation->plan->user_id === (int) $viewer->id,
            'You may only revoke invitations you sent.'
        );

        $invitation->delete();

        return $this->noContent();
    }

    /**
     * Friends only, de-duplicated, never the sender.
     *
     * @return int[]
     */
    private function acceptableFriendIds(Request $request, array $ids): array
    {
        $me = $request->user();
        $friendIds = $me->friendIds();

        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            fn (int $id) => $id !== (int) $me->id && in_array($id, $friendIds, true)
        )));
    }

    /**
     * Every accepted invitation is an activity row for the invitee, carrying enough detail
     * to render the notification without opening the plan first.
     *
     * @param  int[]  $friendIds
     */
    private function notifyInvited(DailyPlan $plan, User $organiser, array $friendIds): void
    {
        if ($friendIds === []) {
            return;
        }

        $payload = [
            'plan_id' => (int) $plan->id,
            'plan_title' => $plan->title,
            'starts_at' => optional($plan->starts_at)->toIso8601String(),
            'location' => $plan->location,
        ];

        $name = trim(($organiser->first_name ?? '').' '.($organiser->last_name ?? ''));

        foreach (User::whereIn('id', $friendIds)->get() as $friend) {
            Notification::record(
                'plan_invitation',
                $friend,
                'Plan invitation',
                ($name !== '' ? $name : 'A friend').' invited you to a plan.',
                $plan,
                $organiser,
                $payload
            );
        }
    }

    private function canSee(DailyPlan $plan, $viewer): bool
    {
        return $plan->visibleTo($viewer);
    }

    /** Where-clause closure for plans of other people. */
    private function visibilityFilter($viewer): \Closure
    {
        $followingIds = $viewer->following()->pluck('following_id')->all();

        return function ($query) use ($viewer, $followingIds) {
            $query->where('visibility', 'public')
                ->orWhere(function ($q) use ($followingIds) {
                    $q->where('visibility', 'followers')->whereIn('user_id', $followingIds);
                })
                ->orWhereHas('invitations', fn ($q) => $q->where('user_id', $viewer->id));
        };
    }

    private function shape(DailyPlan $plan, $viewer, bool $withParticipants = false): array
    {
        $mine = (int) $plan->user_id === (int) $viewer->id;
        $myInvitation = $plan->invitations->firstWhere('user_id', $viewer->id);

        $participants = $plan->invitations->map(fn (DailyPlanInvitation $i) => [
            'id' => $i->id,
            'status' => $i->status,
            'user' => UserResource::public($i->user),
        ]);

        return [
            'id' => (int) $plan->id,
            'title' => $plan->title,
            'subtitle' => $plan->subtitle,
            'description' => $plan->description,
            'location' => $plan->location,
            'starts_at' => optional($plan->starts_at)->toIso8601String(),
            'kind' => $plan->kind,
            'event_id' => $plan->event_id ? (int) $plan->event_id : null,
            'place_id' => $plan->place_id ? (int) $plan->place_id : null,
            'visibility' => $plan->visibility,
            'hidden' => (bool) $plan->hidden,
            'sort_order' => (int) $plan->sort_order,
            'owner' => [
                'id' => (int) $plan->user_id,
                'full_name' => $plan->user?->full_name,
                'username' => $plan->user?->username,
                'avatar' => $plan->user?->profile_photo_url,
            ],
            'is_mine' => $mine,
            'my_invitation_status' => $myInvitation?->status,
            'going_count' => $plan->invitations->where('status', 'accepted')->count() + 1,
            'invitations' => $mine || $withParticipants ? $participants->values()->all() : null,
        ];
    }
}
