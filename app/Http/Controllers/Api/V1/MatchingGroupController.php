<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\UserResource;
use App\Models\Event;
use App\Models\MatchAvailability;
use App\Models\MatchingGroup;
use App\Models\MatchingGroupInvitation;
use App\Models\MatchingGroupMember;
use App\Models\Notification;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\EventMatchingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Group matching. A group is only ever presented as eligible when every accepted
 * member has independently verified attendance, opted in, captured event media and
 * consented to being matched as part of the group.
 */
class MatchingGroupController extends ApiController
{
    public function __construct(
        private readonly EventMatchingService $matching,
        private readonly AttendanceService $attendance,
    ) {
    }

    /** POST /api/v1/events/{event}/match/groups */
    public function store(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $this->matching->requireVerified($user, $event);

        $availability = $this->matching->availabilityFor($user, $event);

        if (! $availability || ! $availability->isDiscoverable()) {
            return $this->deny('Complete your own matching onboarding before creating a group.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:80',
            'note' => 'nullable|string|max:280',
            'max_members' => 'nullable|integer|min:'.MatchingGroup::MIN_MEMBERS.'|max:'.MatchingGroup::MAX_MEMBERS,
        ]);

        $group = DB::transaction(function () use ($event, $user, $validated) {
            $group = MatchingGroup::create([
                'event_id' => $event->id,
                'created_by' => $user->id,
                'name' => $validated['name'],
                'note' => $validated['note'] ?? null,
                'max_members' => $validated['max_members'] ?? 6,
                'status' => MatchingGroup::STATUS_OPEN,
                'expires_at' => $event->matchingEndsAt(),
            ]);

            // Creating the group is the creator's own consent.
            MatchingGroupMember::create([
                'matching_group_id' => $group->id,
                'user_id' => $user->id,
                'role' => MatchingGroupMember::ROLE_OWNER,
                'status' => MatchingGroupMember::STATUS_ACCEPTED,
                'consented_at' => now(),
                'joined_at' => now(),
            ]);

            return $group;
        });

        return $this->ok('Group created.', ['group' => $this->shape($group->fresh(), $user)], 201);
    }

    /** GET /api/v1/events/{event}/match/groups */
    public function index(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $this->matching->requireVerified($user, $event);

        $groups = MatchingGroup::where('event_id', $event->id)
            ->discoverable()
            ->with(['creator', 'members.user'])
            ->latest()
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        $items = collect($groups->items())
            ->map(fn (MatchingGroup $group) => $this->shape($group, $user))
            ->values();

        return $this->paged($groups, 'Groups retrieved.', ['groups' => $items]);
    }

    /** GET /api/v1/match/groups/mine */
    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();

        $memberships = MatchingGroupMember::where('user_id', $user->id)
            ->whereIn('status', [MatchingGroupMember::STATUS_ACCEPTED, MatchingGroupMember::STATUS_INVITED])
            ->with(['group.event', 'group.members.user'])
            ->get();

        $invitations = MatchingGroupInvitation::where('user_id', $user->id)
            ->where('status', MatchingGroupInvitation::STATUS_PENDING)
            ->with(['group.event', 'inviter'])
            ->get()
            ->filter(fn (MatchingGroupInvitation $invitation) => $invitation->isPending())
            ->values();

        return $this->ok('Your groups retrieved.', [
            'groups' => $memberships->map(fn (MatchingGroupMember $member) => $this->shape($member->group, $user)
                + ['my_role' => $member->role, 'my_status' => $member->status])->values(),
            'invitations' => $invitations->map(fn (MatchingGroupInvitation $invitation) => [
                'id' => (int) $invitation->id,
                'group' => $this->shape($invitation->group, $user),
                'invited_by' => UserResource::public($invitation->inviter),
                'expires_at' => optional($invitation->expires_at)->toIso8601String(),
            ])->values(),
        ]);
    }

    /** GET /api/v1/match/groups/{group} */
    public function show(Request $request, MatchingGroup $group): JsonResponse
    {
        $user = $request->user();
        $this->matching->requireVerified($user, $group->event);

        return $this->ok('Group retrieved.', ['group' => $this->shape($group, $user)]);
    }

    /** POST /api/v1/match/groups/{group}/join — joining is itself the member's consent. */
    public function join(Request $request, MatchingGroup $group): JsonResponse
    {
        $user = $request->user();
        $this->matching->requireVerified($user, $group->event);

        $availability = $this->matching->availabilityFor($user, $group->event);

        if (! $availability || ! $availability->isDiscoverable()) {
            return $this->deny('Verify your attendance and finish matching onboarding before joining a group.');
        }

        if ($group->status !== MatchingGroup::STATUS_OPEN) {
            return $this->deny('This group is closed.');
        }

        if ($group->acceptedMembers()->count() >= $group->max_members) {
            return $this->deny('This group is full.');
        }

        $member = MatchingGroupMember::updateOrCreate(
            ['matching_group_id' => $group->id, 'user_id' => $user->id],
            [
                'role' => MatchingGroupMember::ROLE_MEMBER,
                'status' => MatchingGroupMember::STATUS_ACCEPTED,
                'consented_at' => now(),
                'joined_at' => now(),
            ]
        );

        MatchingGroupInvitation::where('matching_group_id', $group->id)
            ->where('user_id', $user->id)
            ->where('status', MatchingGroupInvitation::STATUS_PENDING)
            ->update(['status' => MatchingGroupInvitation::STATUS_ACCEPTED]);

        return $this->ok('You joined the group.', [
            'group' => $this->shape($group->fresh(), $user),
            'membership' => ['role' => $member->role, 'status' => $member->status],
        ]);
    }

    /** POST /api/v1/match/groups/{group}/invitations  { user_id } */
    public function invite(Request $request, MatchingGroup $group): JsonResponse
    {
        $user = $request->user();
        $this->matching->requireVerified($user, $group->event);

        if (! $group->isMember($user)) {
            return $this->deny('Only group members can invite people.', 403);
        }

        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
        ]);

        $invitee = User::findOrFail($validated['user_id']);

        if ((int) $invitee->id === (int) $user->id) {
            return $this->deny('You are already in this group.');
        }

        if ($user->hasBlocked($invitee->id) || $user->isBlockedBy($invitee->id)) {
            return $this->deny('You cannot invite this person.', 403);
        }

        if (! $this->attendance->isVerified($invitee, $group->event)) {
            return $this->deny('That person has not checked in to this event.');
        }

        if ($group->acceptedMembers()->count() >= $group->max_members) {
            return $this->deny('This group is full.');
        }

        $invitation = MatchingGroupInvitation::updateOrCreate(
            ['matching_group_id' => $group->id, 'user_id' => $invitee->id],
            [
                'invited_by' => $user->id,
                'status' => MatchingGroupInvitation::STATUS_PENDING,
                'expires_at' => $group->expires_at ?? now()->addDays(2),
            ]
        );

        MatchingGroupMember::updateOrCreate(
            ['matching_group_id' => $group->id, 'user_id' => $invitee->id],
            ['role' => MatchingGroupMember::ROLE_MEMBER, 'status' => MatchingGroupMember::STATUS_INVITED]
        );

        Notification::record(
            'match_group_invitation',
            $invitee,
            'Group invitation',
            ($user->full_name ?: 'An attendee').' invited you to join "'.$group->name.'" at '.$group->event->event_name.'.',
            $invitation,
            $user,
            [
                'invitation_id' => (int) $invitation->id,
                'group_id' => (int) $group->id,
                'event_id' => (int) $group->event_id,
            ]
        );

        return $this->ok('Invitation sent.', ['invitation_id' => (int) $invitation->id], 201);
    }

    /** POST /api/v1/match/group-invitations/{invitation}/respond  { accept: bool } */
    public function respond(Request $request, MatchingGroupInvitation $invitation): JsonResponse
    {
        $user = $request->user();

        if ((int) $invitation->user_id !== (int) $user->id) {
            return $this->deny('This invitation is not yours.', 403);
        }

        if (! $invitation->isPending()) {
            return $this->deny('This invitation is no longer open.');
        }

        $validated = $request->validate(['accept' => 'required|boolean']);
        $group = $invitation->group;

        if ($validated['accept']) {
            $this->matching->requireVerified($user, $group->event);

            $availability = $this->matching->availabilityFor($user, $group->event);

            if (! $availability || ! $availability->isDiscoverable()) {
                return $this->deny('Finish your matching onboarding before accepting a group invitation.');
            }

            if ($group->acceptedMembers()->count() >= $group->max_members) {
                return $this->deny('This group is full.');
            }
        }

        DB::transaction(function () use ($invitation, $user, $validated, $group) {
            $invitation->status = $validated['accept']
                ? MatchingGroupInvitation::STATUS_ACCEPTED
                : MatchingGroupInvitation::STATUS_DECLINED;
            $invitation->save();

            MatchingGroupMember::where('matching_group_id', $group->id)
                ->where('user_id', $user->id)
                ->update($validated['accept']
                    ? [
                        'status' => MatchingGroupMember::STATUS_ACCEPTED,
                        'consented_at' => now(),
                        'joined_at' => now(),
                    ]
                    : ['status' => MatchingGroupMember::STATUS_DECLINED]);
        });

        return $this->ok($validated['accept'] ? 'You joined the group.' : 'Invitation declined.', [
            'group' => $this->shape($group->fresh(), $user),
        ]);
    }

    /** POST /api/v1/match/groups/{group}/consent */
    public function consent(Request $request, MatchingGroup $group): JsonResponse
    {
        $user = $request->user();

        $member = MatchingGroupMember::where('matching_group_id', $group->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $member) {
            return $this->deny('You are not in this group.', 403);
        }

        $this->matching->requireVerified($user, $group->event);

        $member->consented_at = now();
        $member->status = MatchingGroupMember::STATUS_ACCEPTED;
        $member->joined_at = $member->joined_at ?? now();
        $member->save();

        return $this->ok('Consent recorded.', ['group' => $this->shape($group->fresh(), $user)]);
    }

    /** DELETE /api/v1/match/groups/{group}/members/{user} — leave, or remove as owner. */
    public function removeMember(Request $request, MatchingGroup $group, User $user): JsonResponse
    {
        $actor = $request->user();
        $isSelf = (int) $actor->id === (int) $user->id;

        $actorMember = MatchingGroupMember::where('matching_group_id', $group->id)
            ->where('user_id', $actor->id)->first();

        if (! $isSelf && (! $actorMember || $actorMember->role !== MatchingGroupMember::ROLE_OWNER)) {
            return $this->deny('Only the group owner can remove members.', 403);
        }

        MatchingGroupMember::where('matching_group_id', $group->id)
            ->where('user_id', $user->id)
            ->update(['status' => MatchingGroupMember::STATUS_REMOVED, 'consented_at' => null]);

        MatchingGroupInvitation::where('matching_group_id', $group->id)
            ->where('user_id', $user->id)
            ->where('status', MatchingGroupInvitation::STATUS_PENDING)
            ->update(['status' => MatchingGroupInvitation::STATUS_REVOKED]);

        // The creator leaving closes the group rather than orphaning it.
        if ($isSelf && (int) $group->created_by === (int) $actor->id) {
            $group->status = MatchingGroup::STATUS_CLOSED;
            $group->save();
        }

        return $this->ok($isSelf ? 'You left the group.' : 'Member removed.', [
            'group' => $this->shape($group->fresh(), $actor),
        ]);
    }

    private function deny(string $message, int $status = 422): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [],
        ], $status);
    }

    private function shape(MatchingGroup $group, User $viewer): array
    {
        $group->loadMissing(['event', 'members.user']);

        $availabilities = MatchAvailability::where('event_id', $group->event_id)
            ->whereIn('user_id', $group->members->pluck('user_id'))
            ->get()
            ->keyBy('user_id');

        $accepted = $group->members->where('status', MatchingGroupMember::STATUS_ACCEPTED);
        $eligibleIds = $group->eligibleMembers()->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        return [
            'id' => (int) $group->id,
            'name' => $group->name,
            'note' => $group->note,
            'status' => $group->status,
            'max_members' => (int) $group->max_members,
            'member_count' => $accepted->count(),
            'eligible_count' => count($eligibleIds),
            'fully_eligible' => $group->isFullyEligible(),
            'event' => $group->event ? [
                'id' => (int) $group->event->id,
                'event_name' => $group->event->event_name,
            ] : null,
            'created_by' => (int) $group->created_by,
            'expires_at' => optional($group->expires_at)->toIso8601String(),
            'i_am_member' => $group->isMember($viewer),
            'members' => $group->members->whereIn('status', [
                MatchingGroupMember::STATUS_ACCEPTED, MatchingGroupMember::STATUS_INVITED,
            ])->map(function (MatchingGroupMember $member) use ($availabilities, $eligibleIds) {
                $availability = $availabilities->get($member->user_id);

                return [
                    'user' => UserResource::public($member->user),
                    'role' => $member->role,
                    'status' => $member->status,
                    'consented' => $member->consented_at !== null,
                    'eligible' => in_array((int) $member->user_id, $eligibleIds, true),
                    'has_media' => $availability?->hasMedia() ?? false,
                    'media_type' => $availability?->media_type,
                ];
            })->values()->all(),
        ];
    }
}