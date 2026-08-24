<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\EventResource;
use App\Http\Resources\UserResource;
use App\Models\Experience;
use App\Models\ExperienceView;
use App\Models\SavedEvent;
use App\Models\User;
use App\Models\UserFollow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class UserController extends ApiController
{
    /**
     * GET /api/v1/users/{user}
     */
    public function show(Request $request, User $user): JsonResponse
    {
        $trends = $user->trends()->withCount('likes')->latest()->paginate(8);
        $followers = $user->followers()->with('follower')->get();
        $following = $user->following()->with('following')->get();

        Experience::where('expires_at', '<=', now())->delete();
        $experiences = Experience::where('user_id', $user->id)->active()->latest()->get();

        return $this->ok('User profile retrieved successfully.', [
            'user' => UserResource::one($user, includeEmail: $user->id === $request->user()?->id),
            'followers_count' => $followers->count(),
            'following_count' => $following->count(),
            'experiences' => $experiences->map(fn ($experience) => [
                'id' => $experience->id,
                'title' => $experience->title,
                'description' => $experience->description,
            ])->values(),
        ]);
    }

    /**
     * GET /api/v1/users/{user}/following
     */
    public function following(Request $request, User $user): JsonResponse
    {
        $paginator = $user->following()
            ->with('following')
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($paginator, 'Following retrieved successfully.', [
            'users' => collect($paginator->items())->map(fn ($follow) => UserResource::public($follow->following))->values(),
        ]);
    }

    /**
     * GET /api/v1/users/{user}/followers
     */
    public function followers(Request $request, User $user): JsonResponse
    {
        $paginator = $user->followers()
            ->with('follower')
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($paginator, 'Followers retrieved successfully.', [
            'users' => collect($paginator->items())->map(fn ($follow) => UserResource::public($follow->follower))->values(),
        ]);
    }

    /**
     * POST /api/v1/users/{user}/follow
     */
    public function follow(Request $request, User $user): JsonResponse
    {
        $authUser = $request->user();
        if ($authUser->id === $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot follow yourself.',
                'errors' => [],
            ], 422);
        }

        UserFollow::firstOrCreate([
            'follower_id' => $authUser->id,
            'following_id' => $user->id,
        ]);

        return $this->ok('You are now following '.$user->first_name);
    }

    /**
     * DELETE /api/v1/users/{user}/follow
     */
    public function unfollow(Request $request, User $user): JsonResponse
    {
        UserFollow::where('follower_id', $request->user()->id)
            ->where('following_id', $user->id)
            ->delete();

        return $this->ok('You unfollowed '.$user->first_name);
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
            'profile_pic' => 'nullable|file|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        if ($request->hasFile('profile_pic')) {
            if ($user->profile_pic) {
                Storage::disk('public')->delete($user->profile_pic);
            }
            $path = $request->file('profile_pic')->store('avatars', 'public');
            $validated['profile_pic'] = $path;
        }

        $user->update($validated);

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
}