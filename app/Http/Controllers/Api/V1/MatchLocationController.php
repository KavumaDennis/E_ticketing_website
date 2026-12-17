<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\EventMatch;
use App\Services\MatchLocationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Meetup tracker. Location sharing is a separate, explicit action from matching:
 * confirming a match does not turn it on, and one participant pausing hides everyone.
 */
class MatchLocationController extends ApiController
{
    public function __construct(private readonly MatchLocationService $location)
    {
    }

    /** GET /api/v1/match/matches/{match}/location */
    public function show(Request $request, EventMatch $match): JsonResponse
    {
        return $this->ok('Tracker retrieved.', [
            'tracker' => $this->location->tracker($match, $request->user()),
        ]);
    }

    /** POST /api/v1/match/matches/{match}/location/request */
    public function request(Request $request, EventMatch $match): JsonResponse
    {
        $share = $this->location->request($match, $request->user());

        return $this->ok('Meetup request sent. Nothing is shared until everyone agrees.', [
            'status' => $share->status,
            'tracker' => $this->location->tracker($match->fresh(), $request->user()),
        ]);
    }

    /** POST /api/v1/match/matches/{match}/location/accept */
    public function accept(Request $request, EventMatch $match): JsonResponse
    {
        $share = $this->location->accept($match, $request->user());

        return $this->ok('Location sharing is on for you.', [
            'status' => $share->status,
            'tracker' => $this->location->tracker($match->fresh(), $request->user()),
        ]);
    }

    /** POST /api/v1/match/matches/{match}/location/pause */
    public function pause(Request $request, EventMatch $match): JsonResponse
    {
        $share = $this->location->pause($match, $request->user());

        return $this->ok('Location sharing paused.', [
            'status' => $share->status,
            'tracker' => $this->location->tracker($match->fresh(), $request->user()),
        ]);
    }

    /** POST /api/v1/match/matches/{match}/location/stop */
    public function stop(Request $request, EventMatch $match): JsonResponse
    {
        $share = $this->location->stop($match, $request->user());

        return $this->ok('Location sharing stopped.', [
            'status' => $share->status,
            'tracker' => $this->location->tracker($match->fresh(), $request->user()),
        ]);
    }

    /**
     * POST /api/v1/match/matches/{match}/location  { latitude, longitude, accuracy?, heading? }
     *
     * A real device fix. The server refuses it unless this user is actively sharing.
     */
    public function update(Request $request, EventMatch $match): JsonResponse
    {
        $validated = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|min:0|max:100000',
            'heading' => 'nullable|numeric|between:0,360',
        ]);

        $this->location->update($match, $request->user(), $validated);

        return $this->ok('Position updated.', [
            'tracker' => $this->location->tracker($match->fresh(), $request->user()),
        ]);
    }
}