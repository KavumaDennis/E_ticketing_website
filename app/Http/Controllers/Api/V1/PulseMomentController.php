<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\PulseMomentResource;
use App\Http\Resources\TrendResource;
use App\Models\Event;
use App\Models\EventPulseSetting;
use App\Models\PulseMoment;
use App\Models\PulseMomentComment;
use App\Models\PulseMomentReaction;
use App\Models\PulseReport;
use App\Models\User;
use App\Services\Pulse\PulseMomentService;
use App\Services\Pulse\PulsePolicyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class PulseMomentController extends ApiController
{
    public function __construct(
        private readonly PulsePolicyService $policy,
        private readonly PulseMomentService $moments,
    ) {
    }

    /**
     * GET /api/v1/events/{event}/pulse/moments
     */
    public function index(Request $request, Event $event): JsonResponse
    {
        $viewer = $request->user();
        $settings = $this->policy->settingsFor($event);
        $refusal = $this->policy->viewRefusal($event, $viewer, $settings);

        if ($refusal !== null) {
            return $this->forbidden($refusal);
        }

        $query = PulseMoment::where('event_id', $event->id)
            ->visible()
            ->with(['user', 'reactions']);

        $mediaType = $request->query('media_type');
        if (in_array($mediaType, [PulseMoment::TYPE_IMAGE, PulseMoment::TYPE_VIDEO], true)) {
            $query->where('media_type', $mediaType);
        }

        if ($request->query('sort') === 'popular') {
            $query->orderByDesc('reactions_count')->orderByDesc('created_at');
        } else {
            $query->latest();
        }

        $moments = $query->paginate((int) ($request->integer('per_page', 24) ?: 24));
        $useSigned = $settings->viewing_policy !== EventPulseSetting::POLICY_PUBLIC;

        return $this->paged($moments, 'Event moments retrieved.', [
            'moments' => PulseMomentResource::many($moments->items(), $viewer, $useSigned),
        ]);
    }

    /**
     * POST /api/v1/events/{event}/pulse/moments
     */
    public function store(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $settings = $this->policy->settingsFor($event);
        $refusal = $this->policy->uploadMomentRefusal($event, $user, $settings);

        if ($refusal !== null) {
            return $this->forbidden($refusal);
        }

        $maxKb = (int) config('pulse.moments.max_video_kb', 61440);

        $validated = $request->validate([
            'media' => ['required', 'file', 'max:'.$maxKb],
            'thumbnail' => ['nullable', 'file', 'max:5120'],
            'caption' => ['nullable', 'string', 'max:1000'],
            'width' => ['nullable', 'integer', 'min:1', 'max:12000'],
            'height' => ['nullable', 'integer', 'min:1', 'max:12000'],
            'duration_seconds' => ['nullable', 'integer', 'min:1', 'max:300'],
            'is_sensitive' => ['nullable', 'boolean'],
            'share_to_trends' => ['nullable', 'boolean'],
        ]);

        try {
            $moment = $this->moments->create($event, $user, $request->file('media'), [
                ...$validated,
                'thumbnail' => $request->file('thumbnail'),
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => ['media' => [$e->getMessage()]],
            ], 422);
        }

        $useSigned = $settings->viewing_policy !== EventPulseSetting::POLICY_PUBLIC;

        return $this->ok('Event moment published.', [
            'moment' => PulseMomentResource::one($moment->load(['user', 'reactions', 'event']), $user, $useSigned),
        ], 201);
    }

    /**
     * GET /api/v1/pulse/moments/{moment}
     */
    public function show(Request $request, PulseMoment $moment): JsonResponse
    {
        $viewer = $request->user();
        $event = $moment->event;
        $settings = $this->policy->settingsFor($event);
        $refusal = $this->policy->viewRefusal($event, $viewer, $settings);

        if ($refusal !== null) {
            return $this->forbidden($refusal);
        }

        if ($moment->moderation_status === PulseMoment::MODERATION_REMOVED) {
            return $this->notFound('Moment not found.');
        }

        $moment->increment('views_count');
        $moment->load(['user', 'reactions', 'event']);
        $useSigned = $settings->viewing_policy !== EventPulseSetting::POLICY_PUBLIC;

        return $this->ok('Event moment retrieved.', [
            'moment' => PulseMomentResource::one($moment->fresh(['user', 'reactions', 'event']), $viewer, $useSigned),
        ]);
    }

    /**
     * GET /api/v1/pulse/moments/{moment}/media?viewer=&expires=&signature=
     * Signed media delivery for events whose viewing policy is restricted.
     */
    public function media(Request $request, PulseMoment $moment)
    {
        $viewer = User::find((int) $request->query('viewer'));
        $event = $moment->event;
        $settings = $this->policy->settingsFor($event);

        if (! $event || $this->policy->viewRefusal($event, $viewer, $settings) !== null) {
            abort(403, 'Not authorized to view this event moment.');
        }

        $root = realpath(Storage::disk('public')->path(''));
        $absolute = realpath(Storage::disk('public')->path($moment->media_path));

        if (! $root || ! $absolute || ! is_file($absolute) || ! str_starts_with($absolute, $root.DIRECTORY_SEPARATOR)) {
            abort(404, 'Moment media file not found.');
        }

        return response()->file($absolute, [
            'Content-Type' => $moment->mime_type ?: 'application/octet-stream',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /**
     * DELETE /api/v1/pulse/moments/{moment}
     */
    public function destroy(Request $request, PulseMoment $moment): JsonResponse
    {
        $user = $request->user();
        $isOwner = (int) $moment->user_id === (int) $user->id;
        $isMod = $this->policy->canModerate($moment->event, $user);

        $this->abortUnless($isOwner || $isMod, 'You can only delete your own moments.');

        $this->moments->remove($moment, $isMod && ! $isOwner ? $user : null, $request->input('reason'));

        return $this->ok('Moment removed.');
    }

    /**
     * POST /api/v1/pulse/moments/{moment}/react
     */
    public function react(Request $request, PulseMoment $moment): JsonResponse
    {
        $user = $request->user();
        $refusal = $this->policy->viewRefusal($moment->event, $user);
        if ($refusal !== null) {
            return $this->forbidden($refusal);
        }

        $validated = $request->validate([
            'reaction' => ['nullable', 'string', Rule::in(PulseMomentReaction::ALLOWED_REACTIONS)],
        ]);

        $result = $this->moments->toggleReaction($moment, $user, $validated['reaction'] ?? 'heart');

        return $this->ok('Reaction updated.', $result);
    }

    /**
     * GET /api/v1/pulse/moments/{moment}/comments
     */
    public function comments(Request $request, PulseMoment $moment): JsonResponse
    {
        $viewer = $request->user();
        $refusal = $this->policy->viewRefusal($moment->event, $viewer);
        if ($refusal !== null) {
            return $this->forbidden($refusal);
        }

        $comments = $moment->comments()
            ->where('moderation_status', '!=', 'removed')
            ->with('user')
            ->latest()
            ->paginate((int) ($request->integer('per_page', 30) ?: 30));

        return $this->paged($comments, 'Moment comments retrieved.', [
            'comments' => array_map(
                fn (PulseMomentComment $c) => PulseMomentResource::comment($c, $viewer),
                $comments->items()
            ),
        ]);
    }

    /**
     * POST /api/v1/pulse/moments/{moment}/comments
     */
    public function comment(Request $request, PulseMoment $moment): JsonResponse
    {
        $user = $request->user();
        $refusal = $this->policy->viewRefusal($moment->event, $user);
        if ($refusal !== null) {
            return $this->forbidden($refusal);
        }

        if ($this->policy->isBannedFromEvent($moment->event, $user)) {
            return $this->forbidden('You are restricted from commenting in this event.');
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:500'],
        ]);

        $comment = $this->moments->addComment($moment, $user, $validated['body']);

        return $this->ok('Comment posted.', [
            'comment' => PulseMomentResource::comment($comment, $user),
        ], 201);
    }

    /**
     * DELETE /api/v1/pulse/moment-comments/{comment}
     */
    public function deleteComment(Request $request, PulseMomentComment $comment): JsonResponse
    {
        $user = $request->user();
        $moment = $comment->moment;
        $allowed = (int) $comment->user_id === (int) $user->id
            || ($moment && (int) $moment->user_id === (int) $user->id)
            || ($moment && $this->policy->canModerate($moment->event, $user));

        $this->abortUnless($allowed, 'You cannot delete this comment.');

        $comment->delete();
        if ($moment && $moment->comments_count > 0) {
            $moment->decrement('comments_count');
        }

        return $this->ok('Comment deleted.');
    }

    /**
     * POST /api/v1/pulse/moments/{moment}/share
     */
    public function share(Request $request, PulseMoment $moment): JsonResponse
    {
        $refusal = $this->policy->viewRefusal($moment->event, $request->user());
        if ($refusal !== null) {
            return $this->forbidden($refusal);
        }

        $moment->increment('shares_count');

        return $this->ok('Moment share recorded.', [
            'shares_count' => (int) $moment->fresh()->shares_count,
        ]);
    }

    /**
     * POST /api/v1/pulse/moments/{moment}/report
     */
    public function report(Request $request, PulseMoment $moment): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'reason' => ['required', 'string', Rule::in(PulseReport::REASONS)],
            'details' => ['nullable', 'string', 'max:500'],
        ]);

        $report = PulseReport::create([
            'event_id' => $moment->event_id,
            'reporter_id' => $user->id,
            'reportable_type' => PulseReport::TYPE_MOMENT,
            'reportable_id' => $moment->id,
            'reason' => $validated['reason'],
            'details' => $validated['details'] ?? null,
            'status' => 'open',
        ]);

        if ($validated['reason'] === 'minor_safety' && $moment->moderation_status === PulseMoment::MODERATION_APPROVED) {
            $moment->moderation_status = PulseMoment::MODERATION_FLAGGED;
            $moment->save();
        }

        return $this->ok('Report submitted. Thank you for helping keep PULSE safe.', [
            'report_id' => (int) $report->id,
        ], 201);
    }

    /**
     * POST /api/v1/pulse/moments/{moment}/promote-trend
     * Explicitly publishes the creator's moment to public Trends (consent-gated).
     */
    public function promoteToTrend(Request $request, PulseMoment $moment): JsonResponse
    {
        $user = $request->user();

        try {
            $trend = $this->moments->promoteToTrend($moment, $user);
        } catch (\InvalidArgumentException $e) {
            return $this->forbidden($e->getMessage());
        }

        return $this->ok('Published to Trends.', [
            'trend' => TrendResource::one($trend->load(['user', 'media', 'event']), $user),
        ], 201);
    }

    private function forbidden(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [],
        ], 403);
    }

    private function notFound(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [],
        ], 404);
    }
}
