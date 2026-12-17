<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\EventResource;
use App\Http\Resources\PulseMomentResource;
use App\Http\Resources\PulseStreamResource;
use App\Http\Resources\UserResource;
use App\Models\Event;
use App\Models\EventPulseSetting;
use App\Models\PulseMoment;
use App\Models\PulseMomentComment;
use App\Models\PulseReport;
use App\Models\PulseStream;
use App\Models\PulseStreamComment;
use App\Models\User;
use App\Services\EventCommunityService;
use App\Services\Pulse\PulseMomentService;
use App\Services\Pulse\PulsePolicyService;
use App\Services\Pulse\PulseStreamService;
use App\Services\Pulse\StreamingProviderManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PulseController extends ApiController
{
    public function __construct(
        private readonly PulsePolicyService $policy,
        private readonly PulseStreamService $streams,
        private readonly PulseMomentService $moments,
        private readonly StreamingProviderManager $providers,
    ) {
    }

    /**
     * GET /api/v1/events/{event}/pulse
     * Event-specific PULSE environment overview.
     */
    public function show(Request $request, Event $event): JsonResponse
    {
        $viewer = $request->user();
        $settings = $this->policy->settingsFor($event);

        // Ensure stale or post-event streams are closed before computing counts.
        $this->streams->reconcileEventStreams($event, $settings);

        $status = $this->policy->statusFor($event, $settings);
        $permissions = $this->policy->permissionsPayload($event, $viewer, $settings);
        $event->loadMissing(['organizer', 'media', 'community']);

        $activeStreams = $permissions['can_view']
            ? PulseStream::where('event_id', $event->id)
                ->active()
                ->with('user')
                ->orderByDesc('viewer_count')
                ->orderByDesc('started_at')
                ->get()
            : collect();

        $momentsCount = PulseMoment::where('event_id', $event->id)->visible()->count();
        $replaysCount = PulseStream::where('event_id', $event->id)->replayable()->count();

        $community = EventCommunityService::forEvent($event);
        $communitySummary = $community ? [
            'id' => (int) $community->id,
            'conversation_id' => $community->conversation_id ? (int) $community->conversation_id : null,
            'name' => $community->name(),
            'member_count' => EventCommunityService::memberCount($community),
            'is_member' => $viewer ? EventCommunityService::isMember($community, $viewer) : false,
            'can_join' => $viewer ? EventCommunityService::canJoin($community, $viewer) : false,
        ] : null;

        $provider = $this->providers->provider();

        return $this->ok('Event PULSE loaded.', [
            'pulse' => [
                'event' => EventResource::one($event, $viewer),
                'status' => $status,
                'live_starts_at' => optional($this->policy->liveStartsAt($event, $settings))->toIso8601String(),
                'live_ends_at' => optional($this->policy->liveEndsAt($event, $settings))->toIso8601String(),
                'counts' => [
                    'active_streams' => $activeStreams->count(),
                    'moments' => $momentsCount,
                    'replays' => $replaysCount,
                    'total_live_viewers' => (int) $activeStreams->sum('viewer_count'),
                ],
                'active_streams' => PulseStreamResource::many($activeStreams, $viewer),
                'community' => $communitySummary,
                'permissions' => $permissions,
                'settings' => [
                    'is_enabled' => (bool) $settings->is_enabled,
                    'status_override' => $settings->status_override,
                    'broadcast_policy' => $settings->broadcast_policy,
                    'moment_upload_policy' => $settings->moment_upload_policy,
                    'viewing_policy' => $settings->viewing_policy,
                    'max_concurrent_streams' => (int) $settings->max_concurrent_streams,
                    'allow_replays' => (bool) $settings->allow_replays,
                    'archive_moments_visible' => (bool) $settings->archive_moments_visible,
                    'require_age_confirmation' => (bool) $settings->require_age_confirmation,
                    'archived_at' => optional($settings->archived_at)->toIso8601String(),
                ],
                'streaming' => [
                    'driver' => $provider->driver(),
                    'configured' => $provider->isConfigured(),
                ],
                'realtime' => [
                    'driver' => (string) config('broadcasting.default', 'null'),
                    'key' => config('broadcasting.connections.reverb.key'),
                    'host' => config('broadcasting.connections.reverb.options.host'),
                    'port' => (int) config('broadcasting.connections.reverb.options.port', 8080),
                    'scheme' => (string) config('broadcasting.connections.reverb.options.scheme', 'http'),
                    'event_channel' => "pulse.event.{$event->id}",
                ],
            ],
        ]);
    }

    /**
     * PUT /api/v1/events/{event}/pulse/settings
     * Organizer/admin configuration & lifecycle transitions.
     */
    public function updateSettings(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless(
            $this->policy->canModerate($event, $user),
            'Only this event\'s organizer or admin can update PULSE settings.'
        );

        $validated = $request->validate([
            'is_enabled' => ['sometimes', 'boolean'],
            'status_override' => ['sometimes', 'nullable', Rule::in([
                EventPulseSetting::STATUS_UPCOMING,
                EventPulseSetting::STATUS_LIVE,
                EventPulseSetting::STATUS_ENDED,
                EventPulseSetting::STATUS_ARCHIVED,
            ])],
            'live_starts_at' => ['sometimes', 'nullable', 'date'],
            'live_ends_at' => ['sometimes', 'nullable', 'date'],
            'broadcast_policy' => ['sometimes', Rule::in([
                EventPulseSetting::POLICY_VERIFIED_ATTENDEES,
                EventPulseSetting::POLICY_TICKET_HOLDERS,
                EventPulseSetting::POLICY_ORGANIZER_ONLY,
                EventPulseSetting::POLICY_OPEN,
            ])],
            'moment_upload_policy' => ['sometimes', Rule::in([
                EventPulseSetting::POLICY_VERIFIED_ATTENDEES,
                EventPulseSetting::POLICY_TICKET_HOLDERS,
                EventPulseSetting::POLICY_ORGANIZER_ONLY,
                EventPulseSetting::POLICY_OPEN,
            ])],
            'viewing_policy' => ['sometimes', Rule::in([
                EventPulseSetting::POLICY_PUBLIC,
                EventPulseSetting::POLICY_TICKET_HOLDERS,
                EventPulseSetting::POLICY_VERIFIED_ATTENDEES,
            ])],
            'max_concurrent_streams' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'allow_replays' => ['sometimes', 'boolean'],
            'archive_moments_visible' => ['sometimes', 'boolean'],
            'require_age_confirmation' => ['sometimes', 'boolean'],
        ]);

        $settings = $this->policy->settingsFor($event);
        $settings->fill($validated);

        if (array_key_exists('status_override', $validated)) {
            $settings->archived_at = $validated['status_override'] === EventPulseSetting::STATUS_ARCHIVED
                ? ($settings->archived_at ?? now())
                : null;
        }

        $settings->save();
        $this->streams->reconcileEventStreams($event, $settings);

        return $this->ok('PULSE settings updated.', [
            'status' => $this->policy->statusFor($event, $settings),
            'settings' => $settings->fresh(),
        ]);
    }

    /**
     * GET /api/v1/events/{event}/pulse/reports
     * Organizer moderation queue for reported streams, moments, and comments.
     */
    public function reports(Request $request, Event $event): JsonResponse
    {
        $this->abortUnless(
            $this->policy->canModerate($event, $request->user()),
            'Only the event organizer can review PULSE reports.'
        );

        $status = $request->query('status', 'open');
        $query = PulseReport::where('event_id', $event->id)
            ->with(['reporter', 'reviewer'])
            ->latest();

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        $reports = $query->paginate((int) ($request->integer('per_page', 20) ?: 20));

        $items = array_map(fn (PulseReport $report) => [
            'id' => (int) $report->id,
            'event_id' => (int) $report->event_id,
            'reportable_type' => $report->reportable_type,
            'reportable_id' => (int) $report->reportable_id,
            'reason' => $report->reason,
            'details' => $report->details,
            'status' => $report->status,
            'reporter' => UserResource::public($report->reporter),
            'reviewer' => $report->reviewer ? UserResource::public($report->reviewer) : null,
            'reviewed_at' => optional($report->reviewed_at)->toIso8601String(),
            'created_at' => optional($report->created_at)->toIso8601String(),
        ], $reports->items());

        return $this->paged($reports, 'PULSE reports retrieved.', [
            'reports' => $items,
        ]);
    }

    /**
     * POST /api/v1/pulse/reports/{report}/resolve
     */
    public function resolveReport(Request $request, PulseReport $report): JsonResponse
    {
        $event = $report->event;
        $user = $request->user();
        $this->abortUnless(
            $event && $this->policy->canModerate($event, $user),
            'Only the event organizer can resolve PULSE reports.'
        );

        $validated = $request->validate([
            'action' => ['required', Rule::in(['dismiss', 'remove_content'])],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validated['action'] === 'remove_content') {
            $reason = $validated['reason'] ?? "Removed following {$report->reason} report";

            if ($report->reportable_type === PulseReport::TYPE_MOMENT) {
                $moment = PulseMoment::find($report->reportable_id);
                if ($moment) {
                    $this->moments->remove($moment, $user, $reason);
                }
            } elseif ($report->reportable_type === PulseReport::TYPE_STREAM) {
                $stream = PulseStream::find($report->reportable_id);
                if ($stream) {
                    $this->streams->endStream($stream, $reason, $user);
                }
            } elseif ($report->reportable_type === PulseReport::TYPE_MOMENT_COMMENT) {
                $comment = PulseMomentComment::find($report->reportable_id);
                if ($comment) {
                    $comment->moderation_status = 'removed';
                    $comment->save();
                    $comment->delete();
                }
            } elseif ($report->reportable_type === PulseReport::TYPE_STREAM_COMMENT) {
                $comment = PulseStreamComment::find($report->reportable_id);
                if ($comment) {
                    $comment->moderation_status = 'removed';
                    $comment->save();
                    $comment->delete();
                }
            }

            $report->status = 'actioned';
        } else {
            $report->status = 'dismissed';
        }

        $report->reviewed_by = $user->id;
        $report->reviewed_at = now();
        $report->save();

        return $this->ok('Report updated.', [
            'report' => [
                'id' => (int) $report->id,
                'status' => $report->status,
                'reviewed_at' => optional($report->reviewed_at)->toIso8601String(),
            ],
        ]);
    }

    /**
     * GET /api/v1/users/{user}/pulse-moments
     * Event moments shared by a user in publicly viewable events (for User Profiles).
     */
    public function userMoments(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user();
        $isSelf = $viewer && (int) $viewer->id === (int) $user->id;

        $query = PulseMoment::where('user_id', $user->id)
            ->visible()
            ->with(['user', 'event', 'reactions'])
            ->latest();

        // Hide moments from ticket/attendance-restricted events on someone else's public profile.
        if (! $isSelf) {
            $query->whereDoesntHave('event.pulseSetting', function ($q) {
                $q->whereIn('viewing_policy', [
                    EventPulseSetting::POLICY_TICKET_HOLDERS,
                    EventPulseSetting::POLICY_VERIFIED_ATTENDEES,
                ]);
            });
        }

        $moments = $query->paginate((int) ($request->integer('per_page', 18) ?: 18));

        return $this->paged($moments, 'User event moments retrieved.', [
            'moments' => PulseMomentResource::many($moments->items(), $viewer),
        ]);
    }
}
