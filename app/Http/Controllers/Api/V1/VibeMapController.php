<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Services\VibeHeatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VibeMapController extends ApiController
{
    public function __construct(
        private readonly VibeHeatService $vibeHeat
    ) {
    }

    /**
     * GET /api/v1/map/heatmap
     * Supports worldwide radius queries, viewport bounding boxes, city/country filters, and live-only filtering.
     */
    public function heatmap(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
            'radius_km' => 'nullable|numeric|min:1|max:20000',
            'min_lat' => 'nullable|numeric|between:-90,90',
            'max_lat' => 'nullable|numeric|between:-90,90',
            'min_lng' => 'nullable|numeric|between:-180,180',
            'max_lng' => 'nullable|numeric|between:-180,180',
            'category' => 'nullable|string|max:80',
            'city' => 'nullable|string|max:80',
            'country' => 'nullable|string|max:80',
            'only_live' => 'nullable|boolean',
        ]);

        $payload = $this->vibeHeat->heatmap($validated);

        return $this->ok('Worldwide Live Vibe Heat Map retrieved.', $payload);
    }

    /**
     * GET /api/v1/map/regions
     * Returns dynamic active cities worldwide plus major global hubs.
     */
    public function regions(): JsonResponse
    {
        return $this->ok('Global region vibe summary retrieved.', [
            'regions' => $this->vibeHeat->regionsSummary(),
        ]);
    }

    /**
     * POST /api/v1/map/presence
     */
    public function presence(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
            'city' => 'nullable|string|max:80',
        ]);

        $ping = $this->vibeHeat->recordPresencePing(
            $request->user(),
            (float) $validated['lat'],
            (float) $validated['lng'],
            $validated['city'] ?? null
        );

        return $this->ok('Anonymous radar presence updated.', [
            'city' => $ping->city,
            'expires_at' => optional($ping->expires_at)->toIso8601String(),
        ]);
    }

    /**
     * DELETE /api/v1/map/presence
     */
    public function clearPresence(Request $request): JsonResponse
    {
        $this->vibeHeat->clearPresencePing($request->user());

        return $this->ok('Anonymous radar presence cleared.');
    }
}
