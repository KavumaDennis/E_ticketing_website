<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\PostcardResource;
use App\Models\Place;
use App\Models\Postcard;
use App\Models\VenueClaim;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlaceController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $query = Place::query();

        if ($request->filled('q')) {
            $needle = '%'.trim((string) $request->input('q')).'%';
            $query->where(function ($q) use ($needle) {
                $q->where('name', 'like', $needle)
                    ->orWhere('category', 'like', $needle)
                    ->orWhere('area', 'like', $needle);
            });
        }

        if ($request->boolean('trending')) {
            $query->where('trending', true);
        }

        $places = $query->orderByDesc('trending')
            ->orderBy('name')
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($places, 'Places retrieved successfully.', [
            'places' => collect($places->items())->map(fn ($place) => $this->shape($place))->values(),
        ]);
    }

    public function show(Request $request, Place $place): JsonResponse
    {
        return $this->ok('Place retrieved successfully.', [
            'place' => $this->shape($place, true),
        ]);
    }

    public function posts(Request $request, Place $place): JsonResponse
    {
        $viewer = $request->user();

        $posts = Postcard::with(['user', 'media', 'hashtags', 'event', 'place'])
            ->active()
            ->visibleTo($viewer)
            ->where(function ($q) use ($place) {
                $q->where('place_id', $place->id)
                    ->orWhere('caption', 'like', '%'.$place->name.'%');
            })
            ->latest()
            ->paginate((int) ($request->integer('per_page', 15) ?: 15));

        return $this->paged($posts, 'Tagged posts retrieved.', [
            'posts' => PostcardResource::many($posts->items(), $viewer),
        ]);
    }

    public function claim(Request $request, Place $place): JsonResponse
    {
        $user = $request->user();

        if ($place->claimed) {
            return response()->json([
                'success' => false,
                'message' => 'This place has already been claimed.',
                'errors' => [],
            ], 422);
        }

        $validated = $request->validate([
            'business_name' => 'nullable|string|max:255',
            'contact_email' => 'nullable|email|max:255',
            'evidence' => 'nullable|string|max:2000',
        ]);

        $existing = VenueClaim::where('place_id', $place->id)
            ->where('user_id', $user->id)
            ->where('status', VenueClaim::STATUS_PENDING)
            ->first();

        if ($existing) {
            return response()->json([
                'success' => false,
                'message' => 'You already have a pending claim for this place.',
                'errors' => [],
            ], 422);
        }

        $claim = VenueClaim::create([
            'place_id' => $place->id,
            'user_id' => $user->id,
            'business_name' => $validated['business_name'] ?? null,
            'contact_email' => $validated['contact_email'] ?? null,
            'evidence' => $validated['evidence'] ?? null,
            'status' => VenueClaim::STATUS_PENDING,
        ]);

        return $this->ok('Claim submitted for review.', [
            'claim' => [
                'id' => $claim->id,
                'status' => $claim->status,
            ],
        ], 201);
    }

    private function shape(Place $place, bool $detail = false): array
    {
        $base = [
            'id' => $place->id,
            'name' => $place->name,
            'category' => $place->category,
            'area' => $place->area,
            'address' => $place->address,
            'latitude' => $place->latitude !== null ? (float) $place->latitude : null,
            'longitude' => $place->longitude !== null ? (float) $place->longitude : null,
            'photo' => $place->photo_url,
            'trending' => (bool) $place->trending,
            'claimed' => (bool) $place->claimed,
        ];

        if ($detail) {
            $base['description'] = $place->description;
        }

        return $base;
    }
}
