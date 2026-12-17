<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\PulseStreamResource;
use App\Models\Event;
use App\Models\PulseReport;
use App\Models\PulseStream;
use App\Models\PulseStreamComment;
use App\Models\PulseStreamReaction;
use App\Services\Pulse\PulsePolicyService;
use App\Services\Pulse\PulseStreamService;
use App\Services\Pulse\StreamingProviderManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PulseStreamController extends ApiController
{
    public function __construct(
        private readonly PulsePolicyService $policy,
        private readonly PulseStreamService $streams,
        private readonly StreamingProviderManager $providers,
    ) {
    }

    /**
     * GET /api/v1/events/{event}/pulse/streams
     * Dynamically returns every currently active livestream for the event carousel,
     * plus explicitly consented replays for highlights/archive.
     */
    public function index(Request $request, Event $event): JsonResponse
    {
        $viewer = $request->user();
        $settings = $this->policy->settingsFor($event);
        $refusal = $this->policy->viewRefusal($event, $viewer, $settings);

        if ($refusal !== null) {
            return $this->forbidden($refusal);
        }

        $this->streams->reconcileEventStreams($event, $settings);
        $status = $this->policy->statusFor($event, $settings);

        $active = PulseStream::where('event_id', $event->id)
            ->active()
            ->with(['user', 'event'])
            ->orderByDesc('viewer_count')
            ->orderByDesc('started_at')
            ->get();

        $replays = $settings->allow_replays
            ? PulseStream::where('event_id', $event->id)
                ->replayable()
                ->with(['user', 'event'])
                ->orderByDesc('ended_at')
                ->limit(20)
                ->get()
            : collect();

        return $this->ok('Event streams retrieved.', [
            'event_status' => $status,
            'active_count' => $active->count(),
            'streams' => PulseStreamResource::many($active, $viewer),
            'replays' => PulseStreamResource::many($replays, $viewer),
        ]);
    }

    /**
     * POST /api/v1/events/{event}/pulse/streams
     * Register a new broadcast against the event and obtain signed publisher credentials.
     */
    public function store(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $settings = $this->policy->settingsFor($event);

        // Reconcile stale streams first so an abandoned broadcast does not falsely block a retry.
        $this->streams->reconcileEventStreams($event, $settings);

        $refusal = $this->policy->broadcastRefusal($event, $user, $settings);
        if ($refusal !== null) {
            return $this->forbidden($refusal);
        }

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:140'],
            'description' => ['nullable', 'string', 'max:500'],
            'allow_replay' => ['nullable', 'boolean'],
            'is_sensitive' => ['nullable', 'boolean'],
        ]);

        $provisioned = $this->streams->startBroadcast($event, $user, $validated);

        return $this->ok('Broadcast provisioned. Connect your camera to go live.', [
            'stream' => PulseStreamResource::one($provisioned['stream'], $user),
            'ingest' => $provisioned['ingest'],
        ], 201);
    }

    /**
     * POST /api/v1/pulse/streams/{stream}/go-live
     * Confirms media publishing has started and makes the stream discoverable in the carousel.
     */
    public function goLive(Request $request, PulseStream $stream): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless((int) $stream->user_id === (int) $user->id, 'Only the broadcaster can activate this stream.');

        $eventStatus = $this->policy->statusFor($stream->event);
        if ($eventStatus !== 'live') {
            $this->streams->endStream($stream, 'event_ended');

            return $this->forbidden('This event is no longer live.');
        }

        if ($stream->moderation_status === PulseStream::MODERATION_TERMINATED) {
            return $this->forbidden('This broadcast was terminated by an organizer.');
        }

        $active = $this->streams->markActive($stream);

        return $this->ok('You are now live.', [
            'stream' => PulseStreamResource::one($active, $user),
        ]);
    }

    /**
     * POST /api/v1/pulse/streams/{stream}/heartbeat
     */
    public function heartbeat(Request $request, PulseStream $stream): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless((int) $stream->user_id === (int) $user->id, 'Only the broadcaster can send heartbeats for this stream.');

        if ($this->policy->statusFor($stream->event) !== 'live') {
            $ended = $this->streams->endStream($stream, 'event_ended');

            return $this->ok('Event ended — broadcast closed.', [
                'stream' => PulseStreamResource::one($ended, $user),
            ]);
        }

        $updated = $this->streams->heartbeat($stream);

        return $this->ok('Heartbeat recorded.', [
            'stream' => PulseStreamResource::one($updated, $user),
        ]);
    }

    /**
     * POST /api/v1/pulse/streams/{stream}/end
     */
    public function end(Request $request, PulseStream $stream): JsonResponse
    {
        $user = $request->user();
        $isOwner = (int) $stream->user_id === (int) $user->id;
        $isMod = $this->policy->canModerate($stream->event, $user);

        $this->abortUnless($isOwner || $isMod, 'You are not authorized to end this broadcast.');

        $ended = $this->streams->endStream(
            $stream,
            $isMod && ! $isOwner ? ($request->input('reason') ?: 'Terminated by event organizer') : 'broadcaster_ended',
            $isMod && ! $isOwner ? $user : null
        );

        return $this->ok('Broadcast ended.', [
            'stream' => PulseStreamResource::one($ended, $user),
        ]);
    }

    /**
     * POST /api/v1/pulse/streams/{stream}/fail
     */
    public function fail(Request $request, PulseStream $stream): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless((int) $stream->user_id === (int) $user->id, 'Only the broadcaster can report a broadcast failure.');

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $failed = $this->streams->failStream($stream, $validated['reason'] ?? 'Broadcast interrupted by network or device error.');

        return $this->ok('Broadcast marked as failed.', [
            'stream' => PulseStreamResource::one($failed, $user),
        ]);
    }

    /**
     * POST /api/v1/pulse/streams/{stream}/join
     * Issues a short-lived subscribe-only streaming token and registers viewer presence.
     */
    public function join(Request $request, PulseStream $stream): JsonResponse
    {
        $viewer = $request->user();
        $refusal = $this->policy->viewRefusal($stream->event, $viewer);
        if ($refusal !== null) {
            return $this->forbidden($refusal);
        }

        if ($stream->moderation_status === PulseStream::MODERATION_TERMINATED) {
            return $this->forbidden('This broadcast is no longer available.');
        }

        if (! $stream->isLive() && ! ($stream->allow_replay && $stream->replay_url)) {
            return response()->json([
                'success' => false,
                'message' => 'This livestream has ended.',
                'data' => ['stream' => PulseStreamResource::one($stream->load('user'), $viewer)],
                'errors' => [],
            ], 410);
        }

        $validated = $request->validate([
            'session_key' => ['nullable', 'string', 'max:64'],
        ]);

        $joined = $this->streams->joinAsViewer($stream, $viewer, $validated['session_key'] ?? null);

        return $this->ok('Joined livestream.', [
            'stream' => PulseStreamResource::one($joined['stream'], $viewer),
            'session_key' => $joined['session_key'],
            'playback' => $joined['playback'],
        ]);
    }

    /**
     * POST /api/v1/pulse/streams/{stream}/viewer-heartbeat
     */
    public function viewerHeartbeat(Request $request, PulseStream $stream): JsonResponse
    {
        $validated = $request->validate([
            'session_key' => ['required', 'string', 'max:64'],
        ]);

        $updated = $this->streams->viewerHeartbeat($stream, $validated['session_key']);

        return $this->ok('Viewer heartbeat recorded.', [
            'stream' => PulseStreamResource::one($updated, $request->user()),
        ]);
    }

    /**
     * POST /api/v1/pulse/streams/{stream}/leave
     */
    public function leave(Request $request, PulseStream $stream): JsonResponse
    {
        $validated = $request->validate([
            'session_key' => ['required', 'string', 'max:64'],
        ]);

        $updated = $this->streams->leaveAsViewer($stream, $validated['session_key']);

        return $this->ok('Left livestream.', [
            'stream' => PulseStreamResource::one($updated, $request->user()),
        ]);
    }

    /**
     * GET /api/v1/pulse/streams/{stream}/comments
     */
    public function comments(Request $request, PulseStream $stream): JsonResponse
    {
        $viewer = $request->user();
        $refusal = $this->policy->viewRefusal($stream->event, $viewer);
        if ($refusal !== null) {
            return $this->forbidden($refusal);
        }

        $afterId = $request->integer('after_id', 0);

        $query = $stream->comments()
            ->where('moderation_status', '!=', 'removed')
            ->with('user');

        if ($afterId > 0) {
            $items = $query->where('id', '>', $afterId)->orderBy('id')->limit(60)->get();
        } else {
            $items = $query->orderByDesc('id')->limit(50)->get()->reverse()->values();
        }

        return $this->ok('Stream comments retrieved.', [
            'comments' => $items->map(fn (PulseStreamComment $c) => PulseStreamResource::comment($c, $viewer))->values()->all(),
        ]);
    }

    /**
     * POST /api/v1/pulse/streams/{stream}/comments
     */
    public function comment(Request $request, PulseStream $stream): JsonResponse
    {
        $user = $request->user();
        $refusal = $this->policy->viewRefusal($stream->event, $user);
        if ($refusal !== null) {
            return $this->forbidden($refusal);
        }

        if ($this->policy->isBannedFromEvent($stream->event, $user)) {
            return $this->forbidden('You are restricted from commenting in this event.');
        }

        if (! $stream->isLive()) {
            return $this->forbidden('Live comments close when the broadcast ends.');
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:300'],
        ]);

        $comment = $this->streams->postComment($stream, $user, $validated['body']);

        return $this->ok('Live comment posted.', [
            'comment' => PulseStreamResource::comment($comment, $user),
        ], 201);
    }

    /**
     * DELETE /api/v1/pulse/stream-comments/{comment}
     */
    public function deleteComment(Request $request, PulseStreamComment $comment): JsonResponse
    {
        $user = $request->user();
        $stream = $comment->stream;
        $allowed = (int) $comment->user_id === (int) $user->id
            || ($stream && (int) $stream->user_id === (int) $user->id)
            || ($stream && $this->policy->canModerate($stream->event, $user));

        $this->abortUnless($allowed, 'You cannot delete this live comment.');

        $comment->delete();
        if ($stream && $stream->comments_count > 0) {
            $stream->decrement('comments_count');
        }

        return $this->ok('Comment removed.');
    }

    /**
     * POST /api/v1/pulse/streams/{stream}/reactions
     */
    public function react(Request $request, PulseStream $stream): JsonResponse
    {
        $user = $request->user();
        $refusal = $this->policy->viewRefusal($stream->event, $user);
        if ($refusal !== null) {
            return $this->forbidden($refusal);
        }

        if (! $stream->isLive()) {
            return $this->forbidden('Reactions are only active during a live broadcast.');
        }

        $validated = $request->validate([
            'emoji' => ['required', 'string', Rule::in(PulseStreamReaction::ALLOWED_EMOJIS)],
        ]);

        $result = $this->streams->sendReaction($stream, $user, $validated['emoji']);

        return $this->ok('Reaction sent.', $result, 201);
    }

    /**
     * POST /api/v1/pulse/streams/{stream}/share
     */
    public function share(Request $request, PulseStream $stream): JsonResponse
    {
        $refusal = $this->policy->viewRefusal($stream->event, $request->user());
        if ($refusal !== null) {
            return $this->forbidden($refusal);
        }

        $stream->increment('shares_count');

        return $this->ok('Stream share recorded.', [
            'shares_count' => (int) $stream->fresh()->shares_count,
        ]);
    }

    /**
     * POST /api/v1/pulse/streams/{stream}/report
     */
    public function report(Request $request, PulseStream $stream): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'reason' => ['required', 'string', Rule::in(PulseReport::REASONS)],
            'details' => ['nullable', 'string', 'max:500'],
        ]);

        $report = PulseReport::create([
            'event_id' => $stream->event_id,
            'reporter_id' => $user->id,
            'reportable_type' => PulseReport::TYPE_STREAM,
            'reportable_id' => $stream->id,
            'reason' => $validated['reason'],
            'details' => $validated['details'] ?? null,
            'status' => 'open',
        ]);

        if ($validated['reason'] === 'minor_safety' && $stream->moderation_status === PulseStream::MODERATION_APPROVED) {
            $stream->moderation_status = PulseStream::MODERATION_FLAGGED;
            $stream->save();
        }

        return $this->ok('Livestream reported. Our moderation team and event organizer have been notified.', [
            'report_id' => (int) $report->id,
        ], 201);
    }

    /**
     * POST /api/v1/pulse/streams/{stream}/terminate
     * Organizer/admin immediate kill-switch for unsafe or unauthorized streams.
     */
    public function terminate(Request $request, PulseStream $stream): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless(
            $this->policy->canModerate($stream->event, $user),
            'Only the event organizer or an admin can terminate this broadcast.'
        );

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $ended = $this->streams->endStream(
            $stream,
            $validated['reason'] ?? 'Terminated by event organizer.',
            $user
        );

        return $this->ok('Broadcast terminated.', [
            'stream' => PulseStreamResource::one($ended, $user),
        ]);
    }

    /**
     * POST /api/v1/webhooks/pulse/livekit
     * Authenticated via LiveKit's signed Authorization JWT + body SHA-256 hash.
     */
    public function livekitWebhook(Request $request): JsonResponse
    {
        $provider = $this->providers->provider('livekit');
        $payload = $provider->verifyWebhook(
            (string) $request->getContent(),
            $request->header('Authorization')
        );

        if ($payload === null) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid LiveKit webhook signature.',
                'errors' => [],
            ], 401);
        }

        $this->streams->handleLiveKitWebhook($payload);

        return $this->ok('Webhook processed.');
    }

    private function forbidden(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [],
        ], 403);
    }
}
