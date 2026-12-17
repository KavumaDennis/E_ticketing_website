<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\Event;
use App\Models\Notification;
use App\Models\ReputationEvent;
use App\Models\RewardLedger;
use App\Models\User;
use App\Models\UserAchievement;
use App\Services\AchievementService;
use App\Services\EventCheckoutPricing;
use App\Services\EventCommunityService;
use App\Services\LeaderboardService;
use App\Services\RewardEngine;
use App\Services\RewardService;
use App\Support\EventStaff;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 4 — reputation & rewards.
 *
 *   GET /api/v1/rewards/me     balance, reputation score, recent activity
 *   GET /api/v1/rewards/quote  token side of a checkout (20% cap applied)
 *
 * Balances are server-owned: this controller only reads them, and every
 * mutation happens inside RewardService.
 */
class RewardController extends ApiController
{
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->refresh();

        $ledger = RewardLedger::where('user_id', $user->id)
            ->latest()
            ->limit(15)
            ->get()
            ->map(fn (RewardLedger $entry) => [
                'id' => $entry->id,
                'type' => $entry->type,
                'amount' => (int) $entry->amount,
                'balance_after' => (int) $entry->balance_after,
                'reason' => $entry->reason,
                'source' => $entry->source_type,
                'created_at' => optional($entry->created_at)->toIso8601String(),
            ]);

        $reputation = ReputationEvent::where('user_id', $user->id)
            ->latest()
            ->limit(15)
            ->get()
            ->map(fn (ReputationEvent $event) => [
                'id' => $event->id,
                'event' => $event->event,
                'points' => (int) $event->points,
                'score_after' => (int) $event->score_after,
                'created_at' => optional($event->created_at)->toIso8601String(),
            ]);

        $score = (int) $user->reputation_score;
        $level = AchievementService::levelPayload($score);

        $rules = collect(array_keys((array) config('rewards.rules', [])))
            ->map(fn (string $key) => RewardEngine::rule($key))
            ->filter()
            ->sortBy('sort_order')
            ->map(fn ($rule) => [
                'key' => $rule->key,
                'name' => $rule->name,
                'category' => $rule->category,
                'tokens' => (int) $rule->tokens,
                'reputation' => (int) $rule->reputation,
                'condition_type' => $rule->condition_type,
                'condition_params' => $rule->condition_params,
                'repeatable' => (bool) $rule->is_repeatable,
            ])
            ->values();

        return $this->ok('Rewards retrieved.', [
            'balance' => (int) $user->reward_balance,
            'reputation_score' => $score,
            'level' => $level['level'],
            'next_level' => $level['next'],
            'level_progress' => $level['progress'],
            'points_to_next' => $level['points_to_next'],
            'rank' => self::rankFor($score),
            'token_value' => (float) config('rewards.token_value', 1),
            'cap_percent' => (float) config('rewards.redemption.max_percent', 20),
            'currency' => config('app.currency', 'UGX'),
            'total_earned' => (int) RewardLedger::where('user_id', $user->id)->where('type', 'earn')->sum('amount'),
            'total_redeemed' => (int) abs(RewardLedger::where('user_id', $user->id)->where('type', 'spend')->sum('amount')),
            'leaderboard_listed' => (bool) $user->show_on_leaderboards,
            'ledger' => $ledger->values(),
            'reputation_events' => $reputation->values(),
            'achievements' => AchievementService::forUser($user),
            'achievements_unlocked' => UserAchievement::where('user_id', $user->id)->count(),
            'rules' => $rules,
        ]);
    }

    /**
     * GET /api/v1/users/{user}/rewards
     *
     * Reputation, rank and badges are public parts of a profile; the token balance, totals and
     * ledger are the owner's alone. Every number is read from stored records — nothing here
     * writes, and badges are derived from counts the server already holds.
     */
    public function forUser(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user();
        $isSelf = (int) $viewer->id === (int) $user->id;

        if (! $isSelf && ($user->hasBlocked($viewer->id) || $viewer->hasBlocked($user->id))) {
            return response()->json(['success' => false, 'message' => 'This profile is not available.', 'errors' => []], 403);
        }

        $user->refresh();
        $score = (int) $user->reputation_score;
        $level = AchievementService::levelPayload($score);

        $achievements = AchievementService::forUser($user);

        if (! $isSelf) {
            // Locked badges can expose private activity counts, so a visitor only
            // sees what was actually earned.
            $achievements = array_values(array_filter(array_map(
                fn (array $badge) => $badge['earned'] ? [
                    'key' => $badge['key'],
                    'name' => $badge['name'],
                    'description' => $badge['description'],
                    'category' => $badge['category'],
                    'artwork' => $badge['artwork'],
                    'earned' => true,
                    'unlocked_at' => $badge['unlocked_at'],
                ] : null,
                $achievements
            )));
        }

        $payload = [
            'is_self' => $isSelf,
            'reputation_score' => $score,
            'level' => $level['level'],
            'next_level' => $level['next'],
            'level_progress' => $level['progress'],
            'rank' => self::rankFor($score),
            'ranked_users' => User::where('reputation_score', '>', 0)->count(),
            'badges' => $achievements,
        ];

        if ($isSelf) {
            $payload += [
                'balance' => (int) $user->reward_balance,
                'total_earned' => (int) RewardLedger::where('user_id', $user->id)->where('type', 'earn')->sum('amount'),
                'total_redeemed' => (int) abs(RewardLedger::where('user_id', $user->id)->where('type', 'spend')->sum('amount')),
                'token_value' => (float) config('rewards.token_value', 1),
                'currency' => config('app.currency', 'UGX'),
                'history' => RewardLedger::where('user_id', $user->id)
                    ->latest()
                    ->limit(30)
                    ->get()
                    ->map(fn (RewardLedger $entry) => [
                        'id' => $entry->id,
                        'type' => $entry->type,
                        'amount' => (int) $entry->amount,
                        'balance_after' => (int) $entry->balance_after,
                        'reason' => $entry->reason,
                        'source' => $entry->source_type,
                        'created_at' => optional($entry->created_at)->toIso8601String(),
                    ])->values(),
            ];
        }

        return $this->ok('Profile rewards retrieved.', $payload);
    }

    /**
     * GET /api/v1/rewards/achievements
     */
    public function achievements(Request $request): JsonResponse
    {
        $user = $request->user();
        $level = AchievementService::levelPayload((int) $user->reputation_score);

        return $this->ok('Achievements retrieved.', [
            'achievements' => AchievementService::forUser($user),
            'unlocked_count' => UserAchievement::where('user_id', $user->id)->count(),
            'level' => $level['level'],
            'next_level' => $level['next'],
            'level_progress' => $level['progress'],
            'points_to_next' => $level['points_to_next'],
        ]);
    }

    /**
     * GET /api/v1/rewards/levels
     */
    public function levels(Request $request): JsonResponse
    {
        $score = (int) $request->user()->reputation_score;

        return $this->ok('Reputation levels retrieved.', [
            'levels' => AchievementService::levels()->map(fn ($level) => [
                'key' => $level->key,
                'name' => $level->name,
                'min_score' => (int) $level->min_score,
                'color' => $level->color,
                'icon' => $level->icon,
            ])->values(),
            'reputation_score' => $score,
            'level' => AchievementService::levelPayload($score)['level'],
        ]);
    }

    /**
     * GET /api/v1/rewards/leaderboards?category=&period=&scope=&limit=
     *
     * Categories, scopes (global, friends, following, followers), and windows come from
     * config; each row is filtered by the user's own leaderboard visibility choice.
     */
    public function leaderboards(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['nullable', Rule::in(LeaderboardService::CATEGORIES)],
            'period' => ['nullable', 'string', 'max:10'],
            'scope' => ['nullable', Rule::in(LeaderboardService::SCOPES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $category = $validated['category'] ?? 'reputation';
        $period = $validated['period'] ?? null;
        $scope = $validated['scope'] ?? 'global';
        $limit = (int) ($validated['limit'] ?? 20);

        $payload = LeaderboardService::leaderboard($request->user(), $category, $period, $limit, $scope);

        return $this->ok('Leaderboard retrieved.', $payload + [
            'categories' => LeaderboardService::CATEGORIES,
            'periods' => array_keys(LeaderboardService::periods()),
            'scopes' => LeaderboardService::SCOPES,
        ]);
    }

    /**
     * Backwards-compatible reputation leaderboard (optionally scoped to friends/following/followers).
     */
    public function leaderboard(Request $request): JsonResponse
    {
        $limit = min(50, max(1, (int) ($request->integer('limit', 20) ?: 20)));
        $rawScope = (string) $request->input('scope', 'global');
        $scope = in_array($rawScope, LeaderboardService::SCOPES, true) ? $rawScope : 'global';
        $payload = LeaderboardService::leaderboard($request->user(), 'reputation', 'all', $limit, $scope);

        return $this->ok('Leaderboard retrieved.', $payload + [
            'categories' => LeaderboardService::CATEGORIES,
            'periods' => array_keys(LeaderboardService::periods()),
            'scopes' => LeaderboardService::SCOPES,
        ]);
    }

    /** Competition ranking (ties share a place); a user with no reputation is unranked. */
    private static function rankFor(int $score): ?int
    {
        if ($score <= 0) {
            return null;
        }

        return 1 + User::where('reputation_score', '>', $score)->count();
    }

    /**
     * POST /api/v1/events/{event}/rewards/recognitions
     *
     * Organiser recognition is a deliberate human award for an outstanding
     * member; the amount still comes from the configured achievement or the
     * organizer_recognition rule, never from the request body.
     */
    public function organizerAward(Request $request, Event $event): JsonResponse
    {
        $actor = $request->user();

        $this->abortUnless(EventStaff::canManage($event, $actor), 'Only event staff can award recognition.');

        $organizer = EventStaff::organizerFor($event);

        if ($organizer === null) {
            return response()->json(['success' => false, 'message' => 'This event has no organiser profile.', 'errors' => []], 422);
        }

        $validated = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'title' => ['required', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:280'],
            'achievement_key' => ['nullable', 'string', Rule::exists('achievement_definitions', 'key')],
        ]);

        $recipient = User::findOrFail($validated['user_id']);

        if ((int) $recipient->id === (int) $actor->id) {
            return response()->json(['success' => false, 'message' => 'Recognition is for another member.', 'errors' => []], 422);
        }

        $community = EventCommunityService::forEvent($event);
        $this->abortUnless(
            $community === null || EventCommunityService::isMember($community, $recipient),
            'Recognise a member of this event community.'
        );

        $achievementKey = $validated['achievement_key'] ?? null;
        $tokens = 0;
        $reputation = 0;

        if ($achievementKey === null) {
            $rule = RewardEngine::rule('organizer_recognition');
            $tokens = (int) ($rule->tokens ?? 0);
            $reputation = (int) ($rule->reputation ?? 0);
        }

        $award = RewardEngine::awardOrganizerRecognition(
            $organizer,
            $event,
            $recipient,
            $actor,
            $validated['title'],
            $validated['note'] ?? null,
            $achievementKey,
            $tokens,
            $reputation
        );

        Notification::record(
            'system',
            $recipient,
            'You were recognised',
            $validated['title'].' — '.$event->event_name,
            $event,
            $actor,
            ['organizer_award_id' => (int) $award->id, 'event_id' => (int) $event->id]
        );

        return $this->ok('Recognition awarded.', [
            'award' => [
                'id' => $award->id,
                'title' => $award->title,
                'note' => $award->note,
                'achievement_key' => $award->achievement_key,
                'tokens' => (int) $award->tokens,
                'reputation' => (int) $award->reputation,
            ],
            'recipient' => \App\Http\Resources\UserResource::public($recipient),
        ], 201);
    }

    /**
     * GET /api/v1/rewards/quote?event_id=&ticket_type=&quantity=&tickets=
     *                             &promo_code=&tokens_to_apply=
     */
    public function quote(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'event_id' => 'required|integer|exists:events,id',
            'ticket_type' => 'nullable|in:regular,vip,vvip',
            'quantity' => 'nullable|integer|min:1',
            'tickets' => 'nullable',
            'promo_code' => 'nullable|string|max:80',
            'tokens_to_apply' => 'nullable|integer|min:0',
        ]);

        $event = Event::findOrFail($validated['event_id']);
        $selections = $this->ticketSelections($request);

        if (empty($selections)) {
            return response()->json([
                'success' => false,
                'message' => 'Please select at least one ticket.',
                'errors' => [],
            ], 422);
        }

        $pricing = EventCheckoutPricing::computeForSelections(
            $event,
            $selections,
            $validated['promo_code'] ?? null
        );

        $rewards = RewardService::quote(
            $user,
            (float) $pricing['total_base'],
            isset($validated['tokens_to_apply']) ? (int) $validated['tokens_to_apply'] : null
        );

        return $this->ok('Reward quote generated.', [
            'balance' => $rewards['balance'],
            'token_value' => $rewards['token_value'],
            'cap_percent' => $rewards['cap_percent'],
            'tokens_requested' => $rewards['tokens_requested'],
            'tokens_applied' => $rewards['tokens_applied'],
            'token_discount' => $rewards['token_discount'],
            'total_base' => $rewards['total_base'],
            'total_after_tokens' => $rewards['total_after_tokens'],
            'service_fee' => (float) $pricing['service_fee'],
            'promo_applied' => (bool) $pricing['promo_code_id'],
            'discount_amount' => (float) $pricing['discount_amount'],
            'total_quantity' => (int) $pricing['total_quantity'],
            'currency' => config('app.currency', 'UGX'),
        ]);
    }

    /**
     * Mirrors PaymentController::ticketSelections (kept local so the rewards
     * quote endpoint stays independent of the payments controller).
     */
    private function ticketSelections(Request $request): array
    {
        $allowed = ['regular', 'vip', 'vvip'];
        $selections = [];

        $tickets = $request->input('tickets');
        if (is_string($tickets)) {
            $decoded = json_decode($tickets, true);
            $tickets = is_array($decoded) ? $decoded : null;
        }
        if ($tickets === null && $request->filled('ticket_type') && (int) $request->input('quantity') > 0) {
            $tickets = [$request->input('ticket_type') => (int) $request->input('quantity')];
        }

        if (is_array($tickets)) {
            foreach ($tickets as $type => $qty) {
                $type = strtolower((string) $type);
                $qty = (int) $qty;
                if (in_array($type, $allowed, true) && $qty > 0) {
                    $selections[$type] = $qty;
                }
            }
        }

        return $selections;
    }
}
