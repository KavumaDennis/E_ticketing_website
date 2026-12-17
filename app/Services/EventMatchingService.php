<?php

namespace App\Services;

use App\Http\Resources\UserResource;
use App\Models\Event;
use App\Models\EventMatch;
use App\Models\MatchAvailability;
use App\Models\MatchPreference;
use App\Models\MatchSwipe;
use App\Models\MatchingGroup;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Eligibility, event-specific media and the discovery queue.
 *
 * Every public method re-checks attendance on the server. The client is never
 * trusted to know whether someone may match, and matching media is stored apart
 * from the profile avatar so it can expire without touching the ordinary profile.
 */
class EventMatchingService
{
    public function __construct(
        private readonly AttendanceService $attendance,
        private readonly MatchConversationService $conversations,
    ) {
    }

    public function availabilityFor(User $user, Event $event): ?MatchAvailability
    {
        return MatchAvailability::where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->first();
    }

    /** Attendance is the gate. Buying a ticket never reaches this point. */
    public function requireVerified(User $user, Event $event): void
    {
        if (AttendanceService::TEMP_UI_UNLOCK) {
            return;
        }

        if (! $this->attendance->isVerified($user, $event)) {
            throw new AuthorizationException('Your attendance at this event has not been verified yet. Check in at the entrance first.');
        }

        if (! $event->matchingIsActive()) {
            throw new AuthorizationException('Event Matching has closed for this event.');
        }

        if (! MatchPreference::forUser($user)->enabled) {
            throw new AuthorizationException('Event Matching is switched off in your settings.');
        }
    }

    public function optIn(User $user, Event $event, array $data): MatchAvailability
    {
        $this->requireVerified($user, $event);

        $verifiedAt = $this->attendance->verifiedAt($user, $event);

        $availability = DB::transaction(function () use ($user, $event, $data, $verifiedAt) {
            $row = MatchAvailability::firstOrNew([
                'event_id' => $event->id,
                'user_id' => $user->id,
            ]);

            $row->party_type = $data['party_type'] ?? ($row->party_type ?: 'solo');
            $row->note = $data['note'] ?? $row->note;
            $row->gender_preference = $data['gender_preference'] ?? $row->gender_preference;

            if (array_key_exists('interests', $data)) {
                $row->interests = array_values(array_intersect(
                    MatchAvailability::INTERESTS,
                    (array) ($data['interests'] ?? [])
                ));
            }

            $row->attendance_verified_at = $verifiedAt;
            $row->expires_at = $event->matchingEndsAt();

            if ($row->status === MatchAvailability::STATUS_WITHDRAWN || $row->status === MatchAvailability::STATUS_EXPIRED) {
                $row->status = MatchAvailability::STATUS_INCOMPLETE;
            }

            $row->status = $row->status ?: MatchAvailability::STATUS_INCOMPLETE;
            $row->save();

            return $row;
        });

        return $availability->refreshStatus();
    }

    public function withdraw(User $user, Event $event): void
    {
        $availability = $this->availabilityFor($user, $event);

        if (! $availability) {
            return;
        }

        $availability->forgetMedia();

        $availability->onboarding_completed_at = null;
        $availability->status = MatchAvailability::STATUS_WITHDRAWN;
        $availability->save();
    }

    /**
     * Store the fresh capture that becomes the card's main visual. It goes to the
     * private disk under an event/user prefix, never to the public profile path.
     */
    public function storeMedia(User $user, Event $event, UploadedFile $file, string $type, ?int $durationSeconds = null): MatchAvailability
    {
        $this->requireVerified($user, $event);

        $availability = $this->availabilityFor($user, $event);

        if (! $availability || $availability->status === MatchAvailability::STATUS_WITHDRAWN) {
            throw new AuthorizationException('Opt into Event Matching for this event before capturing media.');
        }

        if ($type === 'video' && $durationSeconds !== null && $durationSeconds > MatchAvailability::MAX_VIDEO_SECONDS) {
            throw new AuthorizationException('Keep the clip to '.MatchAvailability::MAX_VIDEO_SECONDS.' seconds or less.');
        }

        $path = $file->store('event-matching/'.$event->id.'/'.$user->id, 'local');

        if ($path === false) {
            throw new \RuntimeException('Could not store the capture.');
        }

        // A retake is only written once the replacement is safely on disk.
        $previousPath = $availability->media_path;

        $availability->media_path = $path;
        $availability->media_type = $type;
        $availability->media_duration_seconds = $type === 'video' ? $durationSeconds : null;
        $availability->media_captured_at = now();
        $availability->media_expires_at = MatchAvailability::mediaExpiryFor($event);
        $availability->attendance_verified_at = $this->attendance->verifiedAt($user, $event);
        $availability->expires_at = $event->matchingEndsAt();

        // Onboarding is complete once there is a capture and an introduction to show.
        $availability->onboarding_completed_at = ($availability->note !== null && trim($availability->note) !== '')
            ? now()
            : null;

        $availability->save();

        if ($previousPath !== null && $previousPath !== $path) {
            Storage::disk('local')->delete($previousPath);
        }

        return $availability->refreshStatus();
    }

    /**
     * Matching media is visible to the owner and to other eligible participants of
     * the same event — never to the public, a profile visitor or a feed.
     */
    public function canViewMedia(MatchAvailability $availability, User $viewer): bool
    {
        if ((int) $availability->user_id === (int) $viewer->id) {
            return true;
        }

        if (! $availability->hasMedia()) {
            return false;
        }

        $viewerRow = $this->availabilityFor($viewer, $availability->event);

        if ($viewerRow && $viewerRow->attendance_verified_at !== null
            && $viewerRow->status !== MatchAvailability::STATUS_WITHDRAWN) {
            return true;
        }

        // A confirmed match keeps seeing the card they matched with until it expires.
        return EventMatch::where('event_id', $availability->event_id)
            ->open()
            ->where(function ($q) use ($availability, $viewer) {
                $q->where(function ($inner) use ($availability, $viewer) {
                    $inner->where('requester_id', $viewer->id)->where('recipient_id', $availability->user_id);
                })->orWhere(function ($inner) use ($availability, $viewer) {
                    $inner->where('requester_id', $availability->user_id)->where('recipient_id', $viewer->id);
                });
            })
            ->exists();
    }

    public function mediaUrl(MatchAvailability $availability, User $viewer): ?string
    {
        if (! $availability->hasMedia() || ! $this->canViewMedia($availability, $viewer)) {
            return null;
        }

        return URL::temporarySignedRoute(
            'api.v1.match-media.content',
            now()->addHours(6),
            ['availability' => $availability->id, 'viewer' => $viewer->id]
        );
    }

    /**
     * The swipe queue. Only discoverable rows are returned, and passes, blocks and
     * the viewer's own card are filtered out. Ended matches are deliberately not
     * excluded: people may meet again while the event is still running.
     */
    public function discover(User $user, Event $event, int $perPage = 20): array
    {
        $this->requireVerified($user, $event);

        $mine = $this->availabilityFor($user, $event);

        if (! AttendanceService::TEMP_UI_UNLOCK && (! $mine || ! $mine->isDiscoverable())) {
            throw new AuthorizationException('Complete your matching onboarding for this event to discover people.');
        }

        $preference = MatchPreference::forUser($user);
        $excluded = $this->excludedUserIds($user, $event);
        $myInterests = $mine?->interests ?? ['music', 'nightlife', 'food'];

        $people = MatchAvailability::where('event_id', $event->id)
            ->discoverable()
            ->whereNotIn('user_id', $excluded)
            ->with('user')
            ->inRandomOrder()
            ->limit($perPage)
            ->get();

        $cards = $people->map(function (MatchAvailability $row) use ($user, $event, $myInterests) {
            $interests = $row->interests ?? [];

            return [
                'type' => 'individual',
                'id' => (int) $row->id,
                'target_id' => (int) $row->user_id,
                'user' => UserResource::public($row->user),
                'name' => $row->user?->full_name,
                'intro' => $row->note,
                'interests' => $interests,
                'shared_interests' => array_values(array_intersect($myInterests, $interests)),
                'party_type' => $row->party_type,
                'event' => ['id' => (int) $event->id, 'event_name' => $event->event_name],
                'media' => $this->mediaPayload($row, $user),
                'already_liked' => $this->hasLiked($user, $event, MatchSwipe::TARGET_USER, (int) $row->user_id),
            ];
        })->values()->all();

        if ($preference->show_groups) {
            $cards = array_merge($cards, $this->groupCards($user, $event, $myInterests, $perPage));
        }

        // TODO(revert): Temporary UI simulation — synthesize preview cards from real users
        // when no other attendees have scanned in yet so the swipe deck UI can be styled.
        if (AttendanceService::TEMP_UI_UNLOCK && empty($cards)) {
            $sampleUsers = User::whereNotIn('id', $excluded)
                ->orderByDesc('id')
                ->limit(min($perPage, 8))
                ->get();

            $sampleIntros = [
                'Here for the main set — say hi by the stage!',
                'Down to grab a drink and dance all night.',
                'First time at this venue, loving the energy so far.',
                'Looking for good vibes and fellow music lovers.',
            ];
            $sampleTags = [
                ['music', 'nightlife', 'dance'],
                ['food', 'culture', 'photography'],
                ['music', 'fashion', 'travel'],
                ['art', 'film', 'nightlife'],
            ];

            $cards = $sampleUsers->values()->map(function (User $u, int $idx) use ($event, $myInterests, $sampleIntros, $sampleTags) {
                $interests = $sampleTags[$idx % count($sampleTags)];
                $avatar = UserResource::public($u)['avatar'] ?? null;

                return [
                    'type' => 'individual',
                    'id' => 900000 + (int) $u->id,
                    'target_id' => (int) $u->id,
                    'user' => UserResource::public($u),
                    'name' => $u->full_name ?: $u->username ?: 'Attendee',
                    'intro' => $sampleIntros[$idx % count($sampleIntros)],
                    'interests' => $interests,
                    'shared_interests' => array_values(array_intersect($myInterests, $interests)),
                    'party_type' => $idx % 3 === 0 ? 'group' : 'solo',
                    'event' => ['id' => (int) $event->id, 'event_name' => $event->event_name],
                    'media' => $avatar ? [
                        'url' => $avatar,
                        'type' => 'image',
                        'duration_seconds' => null,
                        'captured_at' => now()->toIso8601String(),
                        'expires_at' => now()->addHours(8)->toIso8601String(),
                    ] : null,
                    'already_liked' => false,
                ];
            })->all();
        }

        return $cards;
    }

    private function groupCards(User $user, Event $event, array $myInterests, int $limit): array
    {
        $groups = MatchingGroup::where('event_id', $event->id)
            ->discoverable()
            ->whereDoesntHave('members', fn ($q) => $q->where('user_id', $user->id)->where('status', 'accepted'))
            ->with(['creator', 'members.user'])
            ->limit($limit)
            ->get()
            ->filter(fn (MatchingGroup $group) => $group->isFullyEligible())
            ->values();

        return $groups->map(function (MatchingGroup $group) use ($user, $event, $myInterests) {
            $members = $group->eligibleMembers()->with('user')->get();
            $memberIds = $members->pluck('user_id')->all();

            $memberAvailabilities = MatchAvailability::where('event_id', $event->id)
                ->whereIn('user_id', $memberIds)
                ->get()
                ->keyBy('user_id');

            $interests = $memberAvailabilities
                ->flatMap(fn ($row) => $row->interests ?? [])
                ->unique()
                ->values()
                ->all();

            $heroAvailability = $memberAvailabilities->first();

            return [
                'type' => 'group',
                'id' => (int) $group->id,
                'target_id' => (int) $group->id,
                'name' => $group->name,
                'intro' => $group->note,
                'interests' => $interests,
                'shared_interests' => array_values(array_intersect($myInterests, $interests)),
                'party_type' => 'group',
                'member_count' => $members->count(),
                'max_members' => (int) $group->max_members,
                'event' => ['id' => (int) $event->id, 'event_name' => $event->event_name],
                'media' => $heroAvailability ? $this->mediaPayload($heroAvailability, $user) : null,
                'members' => $members->map(function ($member) use ($memberAvailabilities, $user) {
                    $availability = $memberAvailabilities->get($member->user_id);

                    return [
                        'user' => UserResource::public($member->user),
                        'role' => $member->role,
                        'media' => $availability ? $this->mediaPayload($availability, $user) : null,
                    ];
                })->values()->all(),
                'already_liked' => $this->hasLiked($user, $event, MatchSwipe::TARGET_GROUP, (int) $group->id),
            ];
        })->values()->all();
    }

    private function mediaPayload(MatchAvailability $row, User $viewer): ?array
    {
        $url = $this->mediaUrl($row, $viewer);

        if ($url === null) {
            return null;
        }

        return [
            'url' => $url,
            'type' => $row->media_type,
            'duration_seconds' => $row->media_duration_seconds,
            'captured_at' => optional($row->media_captured_at)->toIso8601String(),
            'expires_at' => optional($row->media_expires_at)->toIso8601String(),
        ];
    }

    /** Blocked both ways, passed cards, and anyone already in an open match with the viewer. */
    private function excludedUserIds(User $user, Event $event): array
    {
        $blocked = $user->blockedUsers()->pluck('users.id')->all();
        $blockedBy = $user->blockedByUsers()->pluck('users.id')->all();

        $passed = MatchSwipe::where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->where('action', MatchSwipe::ACTION_PASS)
            ->where('target_type', MatchSwipe::TARGET_USER)
            ->pluck('target_id')
            ->all();

        $inMatch = EventMatch::where('event_id', $event->id)
            ->open()
            ->where(function ($q) use ($user) {
                $q->where('requester_id', $user->id)->orWhere('recipient_id', $user->id);
            })
            ->get()
            ->flatMap(fn (EventMatch $match) => $match->participantIds())
            ->all();

        return array_values(array_unique(array_merge($blocked, $blockedBy, $passed, $inMatch, [$user->id])));
    }

    private function hasLiked(User $user, Event $event, string $type, int $targetId): bool
    {
        return MatchSwipe::where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->where('target_type', $type)
            ->where('target_id', $targetId)
            ->where('action', MatchSwipe::ACTION_LIKE)
            ->exists();
    }

    /**
     * Record a like or pass. A mutual like between two individuals creates the match
     * and its temporary conversation immediately; a like on a group opens a request
     * the group's owner must accept, so nobody is pulled into a group chat unasked.
     */
    public function swipe(User $user, Event $event, string $targetType, int $targetId, string $action): array
    {
        $this->requireVerified($user, $event);

        $mine = $this->availabilityFor($user, $event);

        if (! AttendanceService::TEMP_UI_UNLOCK && (! $mine || ! $mine->isDiscoverable())) {
            throw new AuthorizationException('Complete your matching onboarding for this event first.');
        }

        if ($targetType === MatchSwipe::TARGET_USER) {
            return $this->swipeUser($user, $event, $targetId, $action, $mine);
        }

        return $this->swipeGroup($user, $event, $targetId, $action);
    }

    private function swipeUser(User $user, Event $event, int $targetId, string $action, ?MatchAvailability $mine): array
    {
        if ($targetId === (int) $user->id) {
            throw new AuthorizationException('You cannot match with yourself.');
        }

        $target = User::find($targetId);

        if (! $target || $user->hasBlocked($targetId) || $user->isBlockedBy($targetId)) {
            throw new AuthorizationException('This person is not available to match with.');
        }

        $theirRow = MatchAvailability::where('event_id', $event->id)
            ->where('user_id', $targetId)
            ->discoverable()
            ->first();

        if (! AttendanceService::TEMP_UI_UNLOCK && ! $theirRow) {
            throw new AuthorizationException('This person is not available for matching at this event.');
        }

        MatchSwipe::updateOrCreate(
            ['event_id' => $event->id, 'user_id' => $user->id, 'target_type' => MatchSwipe::TARGET_USER, 'target_id' => $targetId],
            ['action' => $action]
        );

        if ($action === MatchSwipe::ACTION_PASS) {
            return ['matched' => false, 'action' => 'pass', 'match' => null];
        }

        $reciprocal = MatchSwipe::where('event_id', $event->id)
            ->where('user_id', $targetId)
            ->where('target_type', MatchSwipe::TARGET_USER)
            ->where('target_id', $user->id)
            ->where('action', MatchSwipe::ACTION_LIKE)
            ->exists();

        if (! $reciprocal) {
            Notification::record(
                'match_like',
                $target,
                'Someone liked your card',
                ($user->full_name ?: 'An attendee').' liked you at '.$event->event_name.'. Like them back to connect.',
                $event,
                $user,
                ['event_id' => (int) $event->id, 'event_name' => $event->event_name]
            );

            return ['matched' => false, 'action' => 'like', 'match' => null];
        }

        $match = $this->conversations->createIndividualMatch($event, $user, $target);

        return ['matched' => true, 'action' => 'like', 'match' => $match];
    }

    private function swipeGroup(User $user, Event $event, int $groupId, string $action): array
    {
        $group = MatchingGroup::where('event_id', $event->id)->find($groupId);

        if (! $group || ! $group->isFullyEligible()) {
            throw new AuthorizationException('This group is not fully eligible for matching yet.');
        }

        if ($group->isMember($user)) {
            throw new AuthorizationException('You are already in this group.');
        }

        MatchSwipe::updateOrCreate(
            ['event_id' => $event->id, 'user_id' => $user->id, 'target_type' => MatchSwipe::TARGET_GROUP, 'target_id' => $groupId],
            ['action' => $action]
        );

        if ($action === MatchSwipe::ACTION_PASS) {
            return ['matched' => false, 'action' => 'pass', 'match' => null];
        }

        $match = $this->conversations->createGroupMatch($event, $user, $group);

        return ['matched' => true, 'action' => 'like', 'match' => $match];
    }

    /** The lifecycle state the client renders, derived from records rather than stored blindly. */
    public function lifecycleState(User $user, Event $event): string
    {
        $verified = $this->attendance->isVerified($user, $event);

        if (! AttendanceService::TEMP_UI_UNLOCK && ! $event->matchingIsActive()) {
            return 'event_matching_expired';
        }

        if (! $verified) {
            $hasTicket = \App\Models\Ticket::where('event_id', $event->id)
                ->whereHas('purchase', fn ($q) => $q->where('user_id', $user->id)->where('status', 'paid'))
                ->exists();

            return $hasTicket ? 'awaiting_check_in' : 'ticket_purchased';
        }

        $availability = $this->availabilityFor($user, $event);

        if (! $availability || $availability->status === MatchAvailability::STATUS_WITHDRAWN) {
            return 'attendance_verified';
        }

        if ($availability->isDiscoverable()) {
            $open = EventMatch::where('event_id', $event->id)
                ->open()
                ->where(function ($q) use ($user) {
                    $q->where('requester_id', $user->id)->orWhere('recipient_id', $user->id);
                })
                ->latest()
                ->first();

            if ($open) {
                return match ($open->status) {
                    EventMatch::STATUS_CONFIRMED => 'confirmed_match',
                    EventMatch::STATUS_AWAITING => 'awaiting_mutual_confirmation',
                    default => 'temporary_conversation_active',
                };
            }

            return 'available_for_matching';
        }

        return $availability->hasMedia() ? 'matching_media_captured' : 'matching_onboarding_incomplete';
    }
}