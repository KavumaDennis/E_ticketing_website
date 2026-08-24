<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\EventResource;
use App\Http\Resources\OrganizerResource;
use App\Models\Organizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrganizerController extends ApiController
{
    /**
     * GET /api/v1/organizers
     */
    public function index(Request $request): JsonResponse
    {
        $query = Organizer::withCount('events', 'followers');

        if ($request->filled('search')) {
            $query->where('business_name', 'like', "%{$request->search}%");
        }

        if ($request->boolean('verified')) {
            $query->where('is_verified', true);
        }

        $organizers = $query->orderBy('business_name')->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($organizers, 'Organizers retrieved successfully.', [
            'organizers' => OrganizerResource::many($organizers->items()),
        ]);
    }

    /**
     * GET /api/v1/organizers/{organizer}
     */
    public function show(Request $request, Organizer $organizer): JsonResponse
    {
        $organizer->load(['user', 'events']);

        return $this->ok('Organizer retrieved successfully.', [
            'organizer' => OrganizerResource::one($organizer, includeContact: true),
            'events' => EventResource::many($organizer->events, $request->user()),
        ]);
    }

    /**
     * POST /api/v1/organizers/{organizer}/follow
     */
    public function follow(Request $request, Organizer $organizer): JsonResponse
    {
        $user = $request->user();
        $already = $organizer->followers()->where('user_id', $user->id)->exists();

        if ($already) {
            $organizer->followers()->detach($user->id);
            $status = 'unfollowed';
        } else {
            $organizer->followers()->attach($user->id);

            \App\Models\Notification::create([
                'user_id' => $organizer->user_id,
                'title' => 'New Follower!',
                'message' => "{$user->first_name} is now following {$organizer->business_name}.",
                'type' => 'info',
                'related_id' => $user->id,
                'related_type' => \App\Models\User::class,
                'action_url' => route('user.profile', $user),
            ]);

            $status = 'followed';
        }

        return $this->ok('Follow state updated.', [
            'status' => $status,
            'is_following' => $status === 'followed',
            'followers_count' => (int) $organizer->followers()->count(),
        ]);
    }
}