<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\EventResource;
use App\Http\Resources\UserResource;
use App\Models\Event;
use App\Models\Notification;
use App\Models\Postcard;
use App\Models\SavedEvent;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Models\User;
use App\Models\UserFollow;
use App\Services\AttendanceVisibilityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class UserController extends ApiController
{
    /**
     * GET /api/v1/users/{user}
     *
     * Public, but a bearer token adds the viewer's relationship to the profile: follow state,
     * mutual connections, block state and whether a DM is allowed.
     */
    public function show(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user();
        $isSelf = $viewer && (int) $viewer->id === (int) $user->id;

        $blockedByUser = $viewer && ! $isSelf && $user->hasBlocked($viewer->id);
        $viewerBlocked = $viewer && ! $isSelf && $viewer->hasBlocked($user->id);

        $relationship = [
            'is_self' => (bool) $isSelf,
            'is_following' => false,
            'is_followed_by' => false,
            'is_friend' => false,
            'has_blocked' => (bool) $viewerBlocked,
            'is_blocked_by' => (bool) $blockedByUser,
            'can_message' => false,
            'can_view_upcoming' => (bool) $isSelf,
            'mutual_followers_count' => 0,
            'mutual_followers' => [],
        ];

        if ($viewer && ! $isSelf) {
            $relationship = array_merge($relationship, $this->followFlags($viewer, [$user])[$user->id] ?? []);
            $relationship['can_message'] = $viewer->canDirectMessage($user);
            $relationship['can_view_upcoming'] = AttendanceVisibilityService::canViewUpcoming($viewer, $user);

            // People the viewer follows who also follow this profile.
            $mutualQuery = User::query()
                ->whereIn('id', UserFollow::where('follower_id', $viewer->id)->select('following_id'))
                ->whereIn('id', UserFollow::where('following_id', $user->id)->select('follower_id'))
                ->whereKeyNot($user->id);
            $relationship['mutual_followers_count'] = (clone $mutualQuery)->count();
            $relationship['mutual_followers'] = $mutualQuery->limit(3)->get()
                ->map(fn (User $mutual) => [
                    'id' => $mutual->id,
                    'full_name' => $mutual->full_name,
                    'username' => $mutual->username,
                    'avatar' => $mutual->getProfilePhotoUrlAttribute(),
                ])->values()->all();
        }

        // A profile that blocked the viewer shows only its identity, nothing it has posted.
        $hidden = $blockedByUser;

        $experiences = $hidden ? collect() : Postcard::with('media')
            ->where('user_id', $user->id)
            ->where('kind', Postcard::KIND_EXPERIENCE)
            ->active()
            ->visibleTo($viewer)
            ->latest()
            ->get();

        // Attendance is opt-in and governed by the profile's visibility setting,
        // not merely by being able to load the profile.
        $canViewAttendance = ! $hidden && AttendanceVisibilityService::canView($viewer, $user);

        $stats = [
            'followers_count' => (int) $user->followers()->count(),
            'following_count' => (int) $user->following()->count(),
            'events_attended_count' => $canViewAttendance
                ? (int) TicketCheckIn::where('user_id', $user->id)->distinct()->count('event_id')
                : 0,
            'trends_count' => $hidden ? 0 : (int) $user->trends()->count(),
            'postcards_count' => $hidden ? 0 : (int) Postcard::where('user_id', $user->id)->active()->visibleTo($viewer)->count(),
            'reputation_score' => (int) $user->reputation_score,
            'attendance_visible' => $canViewAttendance,
        ];

        return $this->ok('User profile retrieved successfully.', [
            'user' => UserResource::one($user, includeEmail: (bool) $isSelf),
            'followers_count' => $stats['followers_count'],
            'following_count' => $stats['following_count'],
            'stats' => $stats,
            'relationship' => $relationship,
            // Only the owner sees (and can change) these switches.
            'privacy' => $isSelf ? [
                'attendance_visibility' => $user->attendance_visibility ?: AttendanceVisibilityService::EVERYONE,
                'show_upcoming_events' => (bool) $user->show_upcoming_events,
                'show_on_leaderboards' => (bool) $user->show_on_leaderboards,
                'attendance_options' => AttendanceVisibilityService::OPTIONS,
            ] : null,
            'experiences' => $experiences->map(fn (Postcard $experience) => [
                'id' => $experience->id,
                'caption' => $experience->caption,
                'media' => $experience->media->map(fn ($media) => [
                    'id' => $media->id,
                    'url' => asset('storage/'.ltrim($media->path, '/')),
                    'type' => $media->type,
                ])->values(),
                'expires_at' => optional($experience->expires_at)->toIso8601String(),
            ])->values(),
        ]);
    }

    /**
     * GET /api/v1/users/{user}/events?status=attended|upcoming
     *
     * attended = a verified door check-in, never just a purchase. upcoming = paid tickets the
     * user currently holds for events that have not ended; that reveals where someone will be,
     * so only the user and mutual followers get it.
     */
    public function events(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user();
        $validated = $request->validate([
            'status' => 'nullable|in:attended,upcoming',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);
        $status = $validated['status'] ?? 'attended';
        $perPage = (int) ($validated['per_page'] ?? 15);
        $isSelf = (int) $viewer->id === (int) $user->id;

        $restricted = ! $isSelf && ($status === 'upcoming'
            ? ! AttendanceVisibilityService::canViewUpcoming($viewer, $user)
            : ! AttendanceVisibilityService::canView($viewer, $user));

        if ($restricted) {
            return response()->json([
                'success' => true,
                'message' => 'These events are private.',
                'data' => ['events' => [], 'restricted' => true],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => $perPage, 'total' => 0],
            ]);
        }

        if ($status === 'attended') {
            $query = Event::query()
                ->with('organizer')
                ->whereIn('id', TicketCheckIn::where('user_id', $user->id)->select('event_id'))
                ->addSelect(['events.*', 'checked_in_at' => TicketCheckIn::query()
                    ->selectRaw('MAX(checked_in_at)')
                    ->whereColumn('event_id', 'events.id')
                    ->where('user_id', $user->id)])
                ->orderByDesc('checked_in_at');
        } else {
            $query = Event::query()
                ->with('organizer')
                ->upcoming()
                ->whereIn('id', Ticket::query()
                    ->whereHas('purchase', fn ($q) => $q->where('user_id', $user->id)->where('status', 'paid'))
                    ->select('event_id'))
                ->orderBy('event_date')
                ->orderBy('start_time');
        }

        $paginator = $query->paginate($perPage);

        return $this->paged($paginator, 'Profile events retrieved successfully.', [
            'events' => collect($paginator->items())->map(fn (Event $event) => EventResource::one($event, $viewer) + [
                'checked_in_at' => $event->checked_in_at ? \Illuminate\Support\Carbon::parse($event->checked_in_at)->toIso8601String() : null,
            ])->values(),
            'restricted' => false,
        ]);
    }

    /**
     * GET /api/v1/users/{user}/following?q=
     */
    public function following(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user();
        $perPage = max(1, min(50, (int) ($request->integer('per_page', 20) ?: 20)));

        // If the profile owner blocked the viewer, hide their social graph.
        if ($viewer && (int) $viewer->id !== (int) $user->id && $user->hasBlocked($viewer->id)) {
            return response()->json([
                'success' => true,
                'message' => 'Following retrieved successfully.',
                'data' => ['users' => [], 'restricted' => true],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => $perPage, 'total' => 0],
            ]);
        }

        $blockedIds = $viewer ? $this->blockedUserIds($viewer) : [];
        $needle = trim((string) $request->input('q', ''));

        $query = $user->following()
            ->with(['following' => fn ($q) => $q->with('organizer')->withCount(['followers', 'following'])])
            ->whereHas('following', function ($q) use ($blockedIds, $needle) {
                if (! empty($blockedIds)) {
                    $q->whereNotIn('users.id', $blockedIds);
                }
                if ($needle !== '') {
                    $like = '%'.$needle.'%';
                    $q->where(function ($sub) use ($like) {
                        $sub->where('username', 'like', $like)
                            ->orWhere('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like);
                    });
                }
            })
            ->latest();

        $paginator = $query->paginate($perPage);

        $people = collect($paginator->items())->map(fn ($follow) => $follow->following)->filter();
        $flags = $viewer ? $this->followFlags($viewer, $people) : [];

        return $this->paged($paginator, 'Following retrieved successfully.', [
            'users' => $people->map(fn ($person) => UserResource::public($person) + ($flags[$person->id] ?? []))->values(),
        ]);
    }

    /**
     * GET /api/v1/users/{user}/followers?q=&mutuals=1
     */
    public function followers(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user();
        $perPage = max(1, min(50, (int) ($request->integer('per_page', 20) ?: 20)));

        if ($viewer && (int) $viewer->id !== (int) $user->id && $user->hasBlocked($viewer->id)) {
            return response()->json([
                'success' => true,
                'message' => 'Followers retrieved successfully.',
                'data' => ['users' => [], 'restricted' => true],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => $perPage, 'total' => 0],
            ]);
        }

        $blockedIds = $viewer ? $this->blockedUserIds($viewer) : [];
        $needle = trim((string) $request->input('q', ''));
        $mutualsOnly = $request->boolean('mutuals') && $viewer !== null;

        $query = $user->followers()
            ->with(['follower' => fn ($q) => $q->with('organizer')->withCount(['followers', 'following'])])
            ->whereHas('follower', function ($q) use ($blockedIds, $needle) {
                if (! empty($blockedIds)) {
                    $q->whereNotIn('users.id', $blockedIds);
                }
                if ($needle !== '') {
                    $like = '%'.$needle.'%';
                    $q->where(function ($sub) use ($like) {
                        $sub->where('username', 'like', $like)
                            ->orWhere('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like);
                    });
                }
            });

        if ($mutualsOnly) {
            $query->whereIn('follower_id', UserFollow::where('follower_id', $viewer->id)->select('following_id'));
        }

        $paginator = $query->latest()->paginate($perPage);

        $people = collect($paginator->items())->map(fn ($follow) => $follow->follower)->filter();
        $flags = $viewer ? $this->followFlags($viewer, $people) : [];

        return $this->paged($paginator, 'Followers retrieved successfully.', [
            'users' => $people->map(fn ($person) => UserResource::public($person) + ($flags[$person->id] ?? []))->values(),
        ]);
    }

    /**
     * POST /api/v1/users/{user}/follow
     */
    public function follow(Request $request, User $user): JsonResponse
    {
        $authUser = $request->user();
        if ((int) $authUser->id === (int) $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot follow yourself.',
                'errors' => [],
            ], 422);
        }

        if ($user->hasBlocked($authUser->id) || $authUser->hasBlocked($user->id)) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot follow this account.',
                'errors' => [],
            ], 403);
        }

        $follow = UserFollow::firstOrCreate([
            'follower_id' => $authUser->id,
            'following_id' => $user->id,
        ]);

        $isFollowedBy = UserFollow::where('follower_id', $user->id)
            ->where('following_id', $authUser->id)
            ->exists();

        // Only a new follow is news — re-tapping Follow must not re-notify.
        if ($follow->wasRecentlyCreated) {
            Notification::record(
                'follow',
                $user,
                'New follower',
                ($authUser->full_name ?: 'Someone').' started following you.',
                $authUser,
                $authUser,
                ['mutual' => $isFollowedBy]
            );
        }

        return $this->ok('You are now following '.$user->first_name, [
            'status' => 'followed',
            'is_following' => true,
            'is_followed_by' => $isFollowedBy,
            'is_friend' => $isFollowedBy,
            'followers_count' => (int) $user->followers()->count(),
            'following_count' => (int) $authUser->following()->count(),
        ]);
    }

    /**
     * DELETE /api/v1/users/{user}/follow
     */
    public function unfollow(Request $request, User $user): JsonResponse
    {
        $authUser = $request->user();

        UserFollow::where('follower_id', $authUser->id)
            ->where('following_id', $user->id)
            ->delete();

        $isFollowedBy = UserFollow::where('follower_id', $user->id)
            ->where('following_id', $authUser->id)
            ->exists();

        return $this->ok('You unfollowed '.$user->first_name, [
            'status' => 'unfollowed',
            'is_following' => false,
            'is_followed_by' => $isFollowedBy,
            'is_friend' => false,
            'followers_count' => (int) $user->followers()->count(),
            'following_count' => (int) $authUser->following()->count(),
        ]);
    }

    /**
     * DELETE /api/v1/users/me/followers/{follower}
     * Remove an unwanted follower without blocking them.
     */
    public function removeFollower(Request $request, User $follower): JsonResponse
    {
        $authUser = $request->user();

        UserFollow::where('follower_id', $follower->id)
            ->where('following_id', $authUser->id)
            ->delete();

        return $this->ok('Follower removed.', [
            'removed' => true,
            'followers_count' => (int) $authUser->followers()->count(),
        ]);
    }

    /**
     * POST /api/v1/users/{user}/block
     *
     * A block is a two-way severance: both follow directions go, DMs are refused and the
     * profile's activity disappears for the blocked side. The block row itself is the record.
     */
    public function block(Request $request, User $user): JsonResponse
    {
        $authUser = $request->user();

        if ((int) $authUser->id === (int) $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot block yourself.',
                'errors' => [],
            ], 422);
        }

        $authUser->blockedUsers()->syncWithoutDetaching([$user->id]);

        UserFollow::where(function ($q) use ($authUser, $user) {
            $q->where('follower_id', $authUser->id)->where('following_id', $user->id);
        })->orWhere(function ($q) use ($authUser, $user) {
            $q->where('follower_id', $user->id)->where('following_id', $authUser->id);
        })->delete();

        return $this->ok('You blocked '.$user->first_name);
    }

    /**
     * DELETE /api/v1/users/{user}/block
     */
    public function unblock(Request $request, User $user): JsonResponse
    {
        $request->user()->blockedUsers()->detach($user->id);

        return $this->ok('You unblocked '.$user->first_name);
    }

    /**
     * PUT /api/v1/users/{user}
     */
    public function update(Request $request, User $user): JsonResponse
    {
        $this->abortUnless($user->id === $request->user()->id, 'You may only update your own profile.');

        $validated = $request->validate([
            'first_name' => 'sometimes|string|max:255',
            'last_name' => 'sometimes|string|max:255',
            'username' => 'sometimes|string|max:255|unique:users,username,'.$user->id,
            'bio' => 'nullable|string|max:1000',
            // A number that cannot be normalised must not quietly clear the stored one.
            'phone' => ['nullable', 'string', 'max:20', function ($attribute, $value, $fail) {
                if (User::normalisePhone($value) === null) {
                    $fail('Enter a phone number we can match, for example 0772 000 111.');
                }
            }],
            'profile_pic' => 'nullable|file|image|mimes:jpg,jpeg,png,webp|max:5120',
            // Friends Attending is only as safe as the gate every endpoint reads.
            'attendance_visibility' => ['sometimes', 'string', \Illuminate\Validation\Rule::in(AttendanceVisibilityService::OPTIONS)],
            'show_upcoming_events' => 'sometimes|boolean',
            'show_on_leaderboards' => 'sometimes|boolean',
        ]);

        $previousPic = $user->profile_pic;

        if ($request->hasFile('profile_pic')) {
            $validated['profile_pic'] = $request->file('profile_pic')->store('avatars', 'public');
        }

        $user->update($validated);

        // Retire the replaced file only once the new path is on the record;
        // deleting it first left profile_pic pointing at a missing file
        // whenever the write itself did not land.
        if ($previousPic && $previousPic !== $user->profile_pic) {
            Storage::disk('public')->delete($previousPic);
        }

        return $this->ok('Profile updated successfully.', [
            'user' => UserResource::one($user->fresh(), includeEmail: true),
        ]);
    }

    /**
     * GET /api/v1/users/{user}/saved-events
     */
    public function savedEvents(Request $request, User $user): JsonResponse
    {
        $this->abortUnless($user->id === $request->user()->id, 'You may only view your own saved events.');

        $paginator = SavedEvent::where('user_id', $user->id)
            ->whereHas('event', fn ($q) => $q->upcoming())
            ->with('event.organizer')
            ->latest()
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($paginator, 'Saved events retrieved successfully.', [
            'events' => EventResource::many(collect($paginator->items())->map(fn ($saved) => $saved->event), $user),
        ]);
    }

    /**
     * GET /api/v1/users/search?q=
     *
     * Privacy-conscious discovery: public profiles only (username/name),
     * never phone numbers or emails unless the viewer owns the profile.
     */
    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => 'required|string|min:2|max:100',
        ]);

        $viewer = $request->user();
        $blockedIds = $viewer ? $this->blockedUserIds($viewer) : [];
        $needle = '%'.trim($validated['q']).'%';

        $paginator = User::query()
            ->with('organizer')
            ->withCount(['followers', 'following'])
            ->when(! empty($blockedIds), fn ($q) => $q->whereNotIn('id', $blockedIds))
            ->where(function ($q) use ($needle) {
                $q->where('username', 'like', $needle)
                    ->orWhere('first_name', 'like', $needle)
                    ->orWhere('last_name', 'like', $needle);
            })
            ->latest()
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        $flags = $viewer ? $this->followFlags($viewer, $paginator->items()) : [];

        return $this->paged($paginator, 'Users found.', [
            'users' => collect($paginator->items())->map(fn ($user) => UserResource::public($user) + ($flags[$user->id] ?? []))->values(),
        ]);
    }

    /**
     * GET /api/v1/users/suggested
     * Suggest people to follow: followers you haven't followed back yet, then
     * friends-of-friends (2nd-degree mutuals), then active accounts.
     */
    public function suggested(Request $request): JsonResponse
    {
        $viewer = $request->user();
        $limit = max(1, min(20, (int) ($request->integer('limit', 12) ?: 12)));

        $followingIds = UserFollow::where('follower_id', $viewer->id)->pluck('following_id')->all();
        $blockedIds = $this->blockedUserIds($viewer);
        $excludeIds = array_values(array_unique(array_merge([(int) $viewer->id], $followingIds, $blockedIds)));

        // 1. People who already follow the viewer (follow-back candidates)
        $followBackIds = UserFollow::where('following_id', $viewer->id)
            ->whereNotIn('follower_id', $excludeIds)
            ->latest()
            ->limit($limit)
            ->pluck('follower_id')
            ->all();

        // 2. Friends-of-friends (followed by people the viewer follows)
        $fofIds = [];
        if (count($followBackIds) < $limit && ! empty($followingIds)) {
            $fofIds = UserFollow::whereIn('follower_id', $followingIds)
                ->whereNotIn('following_id', array_merge($excludeIds, $followBackIds))
                ->selectRaw('following_id, COUNT(*) as mutual_cnt')
                ->groupBy('following_id')
                ->orderByDesc('mutual_cnt')
                ->limit($limit - count($followBackIds))
                ->pluck('following_id')
                ->all();
        }

        $orderedIds = array_values(array_unique(array_merge($followBackIds, $fofIds)));

        // 3. Top up with active community members if still under limit
        if (count($orderedIds) < $limit) {
            $fallbackIds = User::query()
                ->whereNotIn('id', array_merge($excludeIds, $orderedIds))
                ->orderByDesc('reputation_score')
                ->latest('id')
                ->limit($limit - count($orderedIds))
                ->pluck('id')
                ->all();
            $orderedIds = array_merge($orderedIds, $fallbackIds);
        }

        if (empty($orderedIds)) {
            return $this->ok('Suggested users retrieved.', ['users' => []]);
        }

        $usersById = User::query()
            ->with('organizer')
            ->withCount(['followers', 'following'])
            ->whereIn('id', $orderedIds)
            ->get()
            ->keyBy('id');

        $orderedUsers = collect($orderedIds)->map(fn ($id) => $usersById->get($id))->filter()->values();
        $flags = $this->followFlags($viewer, $orderedUsers);

        return $this->ok('Suggested users retrieved.', [
            'users' => $orderedUsers->map(fn (User $u) => UserResource::public($u) + ($flags[$u->id] ?? []))->values(),
        ]);
    }

    /**
     * All user IDs blocked by or blocking $viewer (two-way severance).
     *
     * @return int[]
     */
    private function blockedUserIds(User $viewer): array
    {
        $iBlocked = \Illuminate\Support\Facades\DB::table('user_blocks')
            ->where('blocker_id', $viewer->id)
            ->pluck('blocked_id')
            ->all();

        $blockedMe = \Illuminate\Support\Facades\DB::table('user_blocks')
            ->where('blocked_id', $viewer->id)
            ->pluck('blocker_id')
            ->all();

        return array_values(array_unique(array_map('intval', array_merge($iBlocked, $blockedMe))));
    }

    /**
     * Follow state for a batch of profiles in two queries instead of three per row.
     *
     * @return array<int, array{is_following: bool, is_followed_by: bool, is_friend: bool}>
     */
    private function followFlags(User $viewer, iterable $users): array
    {
        $ids = collect($users)
            ->map(fn ($user) => $user instanceof User ? $user->id : $user)
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $following = UserFollow::where('follower_id', $viewer->id)->whereIn('following_id', $ids)->pluck('following_id')->flip();
        $followedBy = UserFollow::where('following_id', $viewer->id)->whereIn('follower_id', $ids)->pluck('follower_id')->flip();

        return $ids->mapWithKeys(fn ($id) => [(int) $id => [
            'is_following' => $following->has((int) $id),
            'is_followed_by' => $followedBy->has((int) $id),
            'is_friend' => $following->has((int) $id) && $followedBy->has((int) $id),
        ]])->all();
    }

    /**
     * POST /api/v1/users/match-contacts
     *
     * The phone sends one SHA-256 per normalised contact number instead of the numbers, so an
     * address book is never uploaded and nothing about those contacts is stored here — the
     * hashes live for this request only. Accounts that never published a phone cannot surface,
     * and the reply carries public profiles plus how the viewer already relates to each one.
     */
    public function matchContacts(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phones' => 'required|array|max:1000',
            'phones.*' => ['required', 'string', 'size:64', 'regex:/^[0-9a-f]{64}$/'],
        ]);

        $viewer = $request->user();
        $blockedIds = $this->blockedUserIds($viewer);
        $hashes = collect($validated['phones'])->unique()->values();

        $found = User::whereIn('phone_hash', $hashes)
            ->with('organizer')
            ->withCount(['followers', 'following'])
            ->whereKeyNot($viewer->id)
            ->when(! empty($blockedIds), fn ($q) => $q->whereNotIn('id', $blockedIds))
            ->orderBy('first_name')
            ->get();

        $flags = $this->followFlags($viewer, $found);
        $matched = $found->pluck('phone_hash')->flip();

        return $this->ok('Contact matches retrieved.', [
            // The client already holds each hash next to the contact it came from, so only the
            // count is echoed back rather than a second copy of the address book.
            'matched' => $found->map(fn (User $user) => UserResource::public($user) + [
                'phone_hash' => $user->phone_hash,
            ] + $flags[$user->id])->values(),
            'matched_count' => $found->count(),
            'unmatched_count' => $hashes->reject(fn ($hash) => $matched->has($hash))->count(),
        ]);
    }
}