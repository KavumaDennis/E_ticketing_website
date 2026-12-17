<?php

namespace App\Services\Pulse;

use App\Models\Event;
use App\Models\EventPulseSetting;
use App\Models\PulseStream;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\EventCommunityService;
use App\Support\EventStaff;
use Illuminate\Support\Carbon;

/**
 * Authoritative server-side policy engine for Akavaako PULSE.
 *
 * Determines event lifecycle status (upcoming | live | ended | archived) and enforces
 * viewing, moment-upload, broadcasting, and moderation authorization using the existing
 * ticketing, attendance check-in, community ban, and organizer staff systems.
 */
class PulsePolicyService
{
    /**
     * TODO(revert): Temporary UI simulation unlock so PULSE can be inspected and styled
     * without requiring a scanned door ticket. Flip back to false to restore enforcement.
     */
    public const TEMP_UI_UNLOCK = true;

    public function __construct(private readonly AttendanceService $attendance)
    {
    }

    public function settingsFor(Event $event): EventPulseSetting
    {
        return EventPulseSetting::firstOrCreate(
            ['event_id' => $event->id],
            [
                'is_enabled' => true,
                'broadcast_policy' => (string) config('pulse.defaults.broadcast_policy', EventPulseSetting::POLICY_VERIFIED_ATTENDEES),
                'moment_upload_policy' => (string) config('pulse.defaults.moment_upload_policy', EventPulseSetting::POLICY_TICKET_HOLDERS),
                'viewing_policy' => (string) config('pulse.defaults.viewing_policy', EventPulseSetting::POLICY_PUBLIC),
                'max_concurrent_streams' => (int) config('pulse.streams.default_max_concurrent', 25),
                'allow_replays' => true,
                'archive_moments_visible' => true,
                'require_age_confirmation' => false,
            ]
        );
    }

    public function liveStartsAt(Event $event, EventPulseSetting $settings): ?Carbon
    {
        return $settings->live_starts_at ?? $event->startsAt();
    }

    public function liveEndsAt(Event $event, EventPulseSetting $settings): ?Carbon
    {
        return $settings->live_ends_at ?? $event->matchingEndsAt();
    }

    /**
     * Resolve the event's PULSE lifecycle state: upcoming | live | ended | archived.
     */
    public function statusFor(Event $event, ?EventPulseSetting $settings = null): string
    {
        if (self::TEMP_UI_UNLOCK) {
            return EventPulseSetting::STATUS_LIVE;
        }

        $settings ??= $this->settingsFor($event);

        if ($settings->archived_at !== null || $settings->status_override === EventPulseSetting::STATUS_ARCHIVED) {
            return EventPulseSetting::STATUS_ARCHIVED;
        }

        if (in_array($settings->status_override, [
            EventPulseSetting::STATUS_UPCOMING,
            EventPulseSetting::STATUS_LIVE,
            EventPulseSetting::STATUS_ENDED,
        ], true)) {
            return $settings->status_override;
        }

        $startsAt = $this->liveStartsAt($event, $settings);
        $endsAt = $this->liveEndsAt($event, $settings);
        $now = now();

        if ($startsAt !== null && $now->lessThan($startsAt)) {
            return EventPulseSetting::STATUS_UPCOMING;
        }

        if ($endsAt !== null && $now->greaterThan($endsAt)) {
            return EventPulseSetting::STATUS_ENDED;
        }

        if ($startsAt !== null) {
            return EventPulseSetting::STATUS_LIVE;
        }

        return $event->isUpcoming() ? EventPulseSetting::STATUS_UPCOMING : EventPulseSetting::STATUS_ENDED;
    }

    public function canModerate(Event $event, ?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return (bool) ($user->is_admin ?? false) || EventStaff::canManage($event, $user);
    }

    public function isBannedFromEvent(Event $event, User $user): bool
    {
        $community = EventCommunityService::forEvent($event);
        if (! $community) {
            return false;
        }

        $participant = EventCommunityService::participant($community, $user);

        return $participant !== null && $participant->banned_at !== null;
    }

    /**
     * Returns null when viewing is permitted, or a clear user-facing refusal reason.
     */
    public function viewRefusal(Event $event, ?User $user, ?EventPulseSetting $settings = null): ?string
    {
        if (self::TEMP_UI_UNLOCK) {
            return null;
        }

        $settings ??= $this->settingsFor($event);

        if (! $settings->is_enabled && ! $this->canModerate($event, $user)) {
            return 'PULSE is turned off for this event.';
        }

        if ($user && $this->canModerate($event, $user)) {
            return null;
        }

        if ($user && $this->isBannedFromEvent($event, $user)) {
            return 'You no longer have access to this event\'s PULSE.';
        }

        $status = $this->statusFor($event, $settings);
        if ($status === EventPulseSetting::STATUS_ARCHIVED && ! $settings->archive_moments_visible) {
            return 'This event\'s PULSE archive has been closed by the organizer.';
        }

        return match ($settings->viewing_policy) {
            EventPulseSetting::POLICY_TICKET_HOLDERS => $this->requireTicketHolder($event, $user, 'Only ticket holders can view PULSE for this event.'),
            EventPulseSetting::POLICY_VERIFIED_ATTENDEES => $this->requireVerifiedAttendee($event, $user, 'Only verified attendees who checked in at the door can view PULSE for this event.'),
            default => null,
        };
    }

    /**
     * Returns null when uploading an Event Moment is permitted, or a refusal reason.
     */
    public function uploadMomentRefusal(Event $event, ?User $user, ?EventPulseSetting $settings = null): ?string
    {
        if (! $user) {
            return 'Sign in to share moments from this event.';
        }

        if (self::TEMP_UI_UNLOCK) {
            return null;
        }

        $settings ??= $this->settingsFor($event);

        if (! $settings->is_enabled) {
            return 'PULSE is turned off for this event.';
        }

        $status = $this->statusFor($event, $settings);
        if ($status === EventPulseSetting::STATUS_UPCOMING) {
            return 'Moments open once the event goes live.';
        }
        if ($status !== EventPulseSetting::STATUS_LIVE) {
            return 'This event has ended. New moments can no longer be uploaded.';
        }

        if ($this->canModerate($event, $user)) {
            return null;
        }

        if ($this->isBannedFromEvent($event, $user)) {
            return 'You have been restricted from posting in this event.';
        }

        return $this->checkParticipationPolicy(
            $event,
            $user,
            $settings->moment_upload_policy,
            'moments'
        );
    }

    /**
     * Returns null when starting a livestream is permitted, or a refusal reason.
     * Ticket ownership alone is NEVER accepted when the policy requires verified attendance.
     */
    public function broadcastRefusal(Event $event, ?User $user, ?EventPulseSetting $settings = null): ?string
    {
        if (! $user) {
            return 'Sign in to go live at this event.';
        }

        if (self::TEMP_UI_UNLOCK) {
            return null;
        }

        $settings ??= $this->settingsFor($event);

        if (! $settings->is_enabled) {
            return 'PULSE livestreaming is turned off for this event.';
        }

        $status = $this->statusFor($event, $settings);
        if ($status === EventPulseSetting::STATUS_UPCOMING) {
            return 'Livestreaming unlocks when the event goes live.';
        }
        if ($status !== EventPulseSetting::STATUS_LIVE) {
            return 'This event has ended. Live broadcasts are closed.';
        }

        $isOrganizer = $this->canModerate($event, $user);

        if (! $isOrganizer && $this->isBannedFromEvent($event, $user)) {
            return 'You are restricted from broadcasting at this event.';
        }

        if (! $isOrganizer) {
            $policyError = $this->checkParticipationPolicy(
                $event,
                $user,
                $settings->broadcast_policy,
                'livestreaming'
            );
            if ($policyError !== null) {
                return $policyError;
            }
        }

        if (! config('pulse.streams.allow_duplicate_broadcaster', false)) {
            $alreadyLive = PulseStream::where('event_id', $event->id)
                ->where('user_id', $user->id)
                ->whereIn('status', [PulseStream::STATUS_SCHEDULED, PulseStream::STATUS_ACTIVE])
                ->exists();

            if ($alreadyLive) {
                return 'You already have an active broadcast in this event. End it before starting a new one.';
            }
        }

        $activeCount = PulseStream::where('event_id', $event->id)->active()->count();
        if ($activeCount >= max(1, (int) $settings->max_concurrent_streams)) {
            return 'This event has reached the maximum number of simultaneous livestreams right now.';
        }

        return null;
    }

    public function permissionsPayload(Event $event, ?User $user, ?EventPulseSetting $settings = null): array
    {
        $settings ??= $this->settingsFor($event);
        $viewRefusal = $this->viewRefusal($event, $user, $settings);
        $uploadRefusal = $this->uploadMomentRefusal($event, $user, $settings);
        $broadcastRefusal = $this->broadcastRefusal($event, $user, $settings);

        return [
            'can_view' => $viewRefusal === null,
            'view_refusal' => $viewRefusal,
            'can_upload_moment' => $uploadRefusal === null,
            'upload_moment_refusal' => $uploadRefusal,
            'can_broadcast' => $broadcastRefusal === null,
            'broadcast_refusal' => $broadcastRefusal,
            'can_moderate' => $this->canModerate($event, $user),
            'is_verified_attendee' => self::TEMP_UI_UNLOCK ? true : ($user ? $this->attendance->isVerified($user, $event) : false),
            'has_paid_ticket' => self::TEMP_UI_UNLOCK ? true : ($user ? EventCommunityService::paidTicketType($user, $event) !== null : false),
        ];
    }

    private function checkParticipationPolicy(Event $event, User $user, string $policy, string $feature): ?string
    {
        return match ($policy) {
            EventPulseSetting::POLICY_ORGANIZER_ONLY => "Only the event organizer and staff can contribute to {$feature} for this event.",
            EventPulseSetting::POLICY_VERIFIED_ATTENDEES => $this->requireVerifiedAttendee(
                $event,
                $user,
                "Verified attendance is required for {$feature}. Have your ticket scanned at the entrance first — owning a ticket alone is not enough."
            ),
            EventPulseSetting::POLICY_TICKET_HOLDERS => $this->requireTicketHolder(
                $event,
                $user,
                "A valid paid ticket for this event is required for {$feature}."
            ),
            EventPulseSetting::POLICY_OPEN => null,
            default => "Verified attendance is required for {$feature}.",
        };
    }

    private function requireVerifiedAttendee(Event $event, ?User $user, string $message): ?string
    {
        if (! $user) {
            return $message;
        }

        return $this->attendance->isVerified($user, $event) ? null : $message;
    }

    private function requireTicketHolder(Event $event, ?User $user, string $message): ?string
    {
        if (! $user) {
            return $message;
        }

        if ($this->attendance->isVerified($user, $event)) {
            return null;
        }

        return EventCommunityService::paidTicketType($user, $event) !== null ? null : $message;
    }
}
