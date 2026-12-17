<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\FeedSignal;
use App\Services\FeedRankingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class FeedSignalController extends ApiController
{
    public function __construct(
        private readonly FeedRankingService $ranking
    ) {
    }

    /**
     * POST /api/v1/feed/signals
     * Batched closed-loop telemetry endpoint for impressions, dwell time, watch completion,
     * quick skips, clicks, and "not interested" negative feedback.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'signals' => 'required|array|min:1|max:50',
            'signals.*.entity_type' => ['required', 'string', Rule::in([
                FeedSignal::ENTITY_TREND,
                FeedSignal::ENTITY_EVENT,
                FeedSignal::ENTITY_POSTCARD,
            ])],
            'signals.*.entity_id' => 'required|integer|min:1',
            'signals.*.signal' => ['required', 'string', Rule::in([
                FeedSignal::SIGNAL_IMPRESSION,
                FeedSignal::SIGNAL_DWELL,
                FeedSignal::SIGNAL_WATCH_COMPLETE,
                FeedSignal::SIGNAL_SKIP,
                FeedSignal::SIGNAL_NOT_INTERESTED,
                FeedSignal::SIGNAL_CLICK,
            ])],
            'signals.*.duration_ms' => 'nullable|integer|min:0|max:3600000',
            'signals.*.watch_ratio' => 'nullable|numeric|min:0|max:2',
        ]);

        if (! Schema::hasTable('feed_signals')) {
            return $this->ok('Signals accepted.', ['recorded' => 0]);
        }

        $now = now();
        $rows = [];
        $shouldInvalidate = false;

        foreach ($validated['signals'] as $entry) {
            $sig = $entry['signal'];
            if (in_array($sig, [
                FeedSignal::SIGNAL_NOT_INTERESTED,
                FeedSignal::SIGNAL_SKIP,
                FeedSignal::SIGNAL_WATCH_COMPLETE,
            ], true)) {
                $shouldInvalidate = true;
            }

            $rows[] = [
                'user_id' => $user->id,
                'entity_type' => $entry['entity_type'],
                'entity_id' => (int) $entry['entity_id'],
                'signal' => $sig,
                'duration_ms' => (int) ($entry['duration_ms'] ?? 0),
                'watch_ratio' => isset($entry['watch_ratio']) ? round((float) $entry['watch_ratio'], 3) : null,
                'created_at' => $now,
            ];
        }

        if (! empty($rows)) {
            FeedSignal::insert($rows);
        }

        if ($shouldInvalidate) {
            $this->ranking->invalidateViewerProfile((int) $user->id);
        }

        return $this->ok('Signals recorded.', [
            'recorded' => count($rows),
        ], 201);
    }
}
