<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\UserResource;
use App\Models\Event;
use App\Models\MatchAvailability;
use App\Models\MatchPreference;
use App\Models\User;
use App\Services\EventMatchingService;
use App\Services\MatchConversationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Event Matching opt-in, onboarding capture and discovery.
 *
 * Eligibility is decided here on the server from the check-in record, never from
 * anything the client sends. The captured media is event-specific and private.
 */
class MatchController extends ApiController
{
    public function __construct(
        private readonly EventMatchingService $matching,
        private readonly MatchConversationService $conversations,
    ) {
    }

    /**
     * POST /api/v1/events/{event}/match/availability
     *
     * Opt in and set the card's introduction, interests and party type. Media is
     * captured separately, so this alone never makes someone discoverable.
     */
    public function setAvailability(Request $request, Event $event): JsonResponse
    {
        $validated = $request->validate([
            'party_type' => 'nullable|in:solo,group',
            'note' => 'nullable|string|max:280',
            'gender_preference' => 'nullable|in:no_preference,women,men,non_binary',
            'interests' => 'nullable|array|max:16',
            'interests.*' => ['string', Rule::in(MatchAvailability::INTERESTS)],
        ]);

        $availability = $this->matching->optIn($request->user(), $event, $validated);

        return $this->ok('Matching profile saved.', [
            'availability' => $this->shape($availability, $request->user()),
            'state' => $this->matching->lifecycleState($request->user(), $event),
        ]);
    }

    public function leave(Request $request, Event $event): JsonResponse
    {
        $this->matching->withdraw($request->user(), $event);

        return $this->ok('You have left Event Matching for this event.');
    }

    /** GET /api/v1/events/{event}/match/me */
    public function me(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $availability = $this->matching->availabilityFor($user, $event);

        return $this->ok('Matching profile retrieved.', [
            'availability' => $availability ? $this->shape($availability, $user) : null,
            'state' => $this->matching->lifecycleState($user, $event),
            'attendance_verified' => \App\Services\AttendanceService::TEMP_UI_UNLOCK ? true : ($availability?->attendance_verified_at !== null),
            'matching_active' => \App\Services\AttendanceService::TEMP_UI_UNLOCK ? true : $event->matchingIsActive(),
            'matching_ends_at' => optional($event->matchingEndsAt() ?? now()->addHours(12))->toIso8601String(),
            'interests_vocabulary' => MatchAvailability::INTERESTS,
            'max_video_seconds' => MatchAvailability::MAX_VIDEO_SECONDS,
        ]);
    }

    /**
     * POST /api/v1/events/{event}/match/media  (multipart: media, type, duration_seconds?)
     *
     * The fresh capture that replaces the profile picture on the matching card only.
     * It is written to the private disk and expires with the event.
     */
    public function captureMedia(Request $request, Event $event): JsonResponse
    {
        $validated = $request->validate([
            'media' => 'required|file|max:20480',
            'type' => 'required|in:image,video',
            'duration_seconds' => 'nullable|integer|min:1|max:'.MatchAvailability::MAX_VIDEO_SECONDS,
        ]);

        $file = $request->file('media');
        $type = $validated['type'];

        if ($type === 'image') {
            $request->validate(['media' => 'image|mimes:jpg,jpeg,png,webp']);
        } else {
            $request->validate(['media' => 'mimes:mp4,mov,webm,m4v']);
        }

        $availability = $this->matching->storeMedia(
            $request->user(),
            $event,
            $file,
            $type,
            $validated['duration_seconds'] ?? null
        );

        return $this->ok('Capture saved.', [
            'availability' => $this->shape($availability, $request->user()),
            'state' => $this->matching->lifecycleState($request->user(), $event),
        ], 201);
    }

    /**
     * GET /api/v1/match/media/{availability}?viewer=…  (signed)
     *
     * RN media elements cannot send a bearer token, so the grant is a short-lived
     * signature pinning the viewer. Eligibility is re-checked on every request and
     * reads are confined to the private disk root.
     */
    public function media(Request $request, int $availability)
    {
        $row = MatchAvailability::find($availability);

        if (! $row) {
            abort(404, 'Matching media not found.');
        }

        $viewer = User::find((int) $request->query('viewer'));

        if (! $viewer || ! $this->matching->canViewMedia($row, $viewer)) {
            abort(403, 'Not allowed to view this matching media.');
        }

        $root = realpath(Storage::disk('local')->path(''));
        $absolute = realpath(Storage::disk('local')->path($row->media_path));

        if (! $root || ! $absolute || ! is_file($absolute) || ! str_starts_with($absolute, $root.DIRECTORY_SEPARATOR)) {
            abort(404, 'Matching media not found.');
        }

        $mime = $row->media_type === 'video' ? 'video/mp4' : 'image/jpeg';

        return response()->file($absolute, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.addslashes(basename($row->media_path)).'"',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /** GET /api/v1/events/{event}/match/discover */
    public function discover(Request $request, Event $event): JsonResponse
    {
        $cards = $this->matching->discover(
            $request->user(),
            $event,
            (int) ($request->integer('per_page', 20) ?: 20)
        );

        return $this->ok('Discovery cards retrieved.', [
            'cards' => $cards,
            'event' => ['id' => (int) $event->id, 'event_name' => $event->event_name],
        ]);
    }

    /** POST /api/v1/events/{event}/match/swipe  { target_type, target_id, action } */
    public function swipe(Request $request, Event $event): JsonResponse
    {
        $validated = $request->validate([
            'target_type' => 'required|in:user,group',
            'target_id' => 'required|integer|min:1',
            'action' => 'required|in:like,pass',
        ]);

        $result = $this->matching->swipe(
            $request->user(),
            $event,
            $validated['target_type'],
            (int) $validated['target_id'],
            $validated['action']
        );

        $match = $result['match'];

        return $this->ok(
            $result['matched'] ? 'It\'s a match.' : ($result['action'] === 'pass' ? 'Passed.' : 'Like sent.'),
            [
                'matched' => $result['matched'],
                'action' => $result['action'],
                'match' => $match
                    ? $this->conversations->payload($match, $request->user())
                    : null,
            ],
            $result['matched'] ? 201 : 200
        );
    }

    /**
     * GET /api/v1/events/{event}/match/browse
     *
     * Kept for the existing client, now gated on the same eligibility as discovery.
     */
    public function browse(Request $request, Event $event): JsonResponse
    {
        $cards = $this->matching->discover(
            $request->user(),
            $event,
            (int) ($request->integer('per_page', 20) ?: 20)
        );

        $people = collect($cards)->where('type', 'individual')->map(fn ($card) => [
            'user' => $card['user'],
            'party_type' => $card['party_type'],
            'note' => $card['intro'],
            'interests' => $card['interests'],
            'media' => $card['media'],
        ])->values();

        return $this->ok('Attendees retrieved.', ['people' => $people]);
    }

    /** GET /api/v1/match/preferences */
    public function preferences(Request $request): JsonResponse
    {
        return $this->ok('Preferences retrieved.', [
            'preferences' => $this->shapePreferences(MatchPreference::forUser($request->user())),
        ]);
    }

    /** PUT /api/v1/match/preferences */
    public function updatePreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => 'sometimes|boolean',
            'show_groups' => 'sometimes|boolean',
            'gender_preference' => 'nullable|in:no_preference,women,men,non_binary',
            'rediscover_after_end' => 'sometimes|boolean',
        ]);

        $preference = MatchPreference::forUser($request->user());
        $preference->fill($validated);
        $preference->save();

        return $this->ok('Preferences saved.', [
            'preferences' => $this->shapePreferences($preference),
        ]);
    }

    private function shapePreferences(MatchPreference $preference): array
    {
        return [
            'enabled' => (bool) $preference->enabled,
            'show_groups' => (bool) $preference->show_groups,
            'gender_preference' => $preference->gender_preference,
            'rediscover_after_end' => (bool) $preference->rediscover_after_end,
        ];
    }

    private function shape(MatchAvailability $row, User $viewer): array
    {
        return [
            'id' => (int) $row->id,
            'event_id' => (int) $row->event_id,
            'party_type' => $row->party_type,
            'note' => $row->note,
            'interests' => $row->interests ?? [],
            'gender_preference' => $row->gender_preference,
            'status' => $row->status,
            'attendance_verified_at' => optional($row->attendance_verified_at)->toIso8601String(),
            'onboarding_completed_at' => optional($row->onboarding_completed_at)->toIso8601String(),
            'media' => $row->hasMedia() ? [
                'url' => $this->matching->mediaUrl($row, $viewer),
                'type' => $row->media_type,
                'duration_seconds' => $row->media_duration_seconds,
                'captured_at' => optional($row->media_captured_at)->toIso8601String(),
                'expires_at' => optional($row->media_expires_at)->toIso8601String(),
            ] : null,
            'expires_at' => optional($row->expires_at)->toIso8601String(),
            'user' => UserResource::public($row->user),
        ];
    }
}