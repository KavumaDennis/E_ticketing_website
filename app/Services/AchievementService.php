<?php

namespace App\Services;

use App\Models\AchievementDefinition;
use App\Models\ConversationParticipant;
use App\Models\Event;
use App\Models\EventRecommendation;
use App\Models\Message;
use App\Models\OrganizerAward;
use App\Models\Postcard;
use App\Models\ReputationLevel;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Models\UserAchievement;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Achievement evaluation and the reputation ladder.
 *
 * Progress is always measured from stored records (check-ins, messages,
 * postcards, recommendations), so a badge can never be granted because the
 * client said so. Definitions are database rows; config is only the seed.
 */
class AchievementService
{
    public static function definitions(): Collection
    {
        if (! AchievementDefinition::query()->exists()) {
            foreach ((array) config('rewards.achievements', []) as $row) {
                AchievementDefinition::updateOrCreate(['key' => $row['key']], $row);
            }
        }

        return AchievementDefinition::active()->orderBy('sort_order')->get();
    }

    public static function levels(): Collection
    {
        if (! ReputationLevel::query()->exists()) {
            foreach ((array) config('rewards.levels', []) as $row) {
                ReputationLevel::updateOrCreate(['key' => $row['key']], $row);
            }
        }

        return ReputationLevel::ordered()->get();
    }

    /**
     * The level a score sits in, plus how far the next one is.
     *
     * @return array{level: array|null, next: array|null, progress: float, points_to_next: int|null}
     */
    public static function levelPayload(int $score): array
    {
        $levels = static::levels();
        $current = $levels->filter(fn (ReputationLevel $level) => $level->min_score <= $score)->last();
        $next = $levels->first(fn (ReputationLevel $level) => $level->min_score > $score);

        $progress = 1.0;

        if ($current !== null && $next !== null && $next->min_score > $current->min_score) {
            $progress = max(0.0, min(1.0, ($score - $current->min_score) / ($next->min_score - $current->min_score)));
        }

        return [
            'level' => $current ? static::levelArray($current) : null,
            'next' => $next ? static::levelArray($next) : null,
            'progress' => round($progress, 4),
            'points_to_next' => $next ? max(0, $next->min_score - $score) : null,
        ];
    }

    private static function levelArray(ReputationLevel $level): array
    {
        return [
            'key' => $level->key,
            'name' => $level->name,
            'min_score' => (int) $level->min_score,
            'color' => $level->color,
            'icon' => $level->icon,
        ];
    }

    /** Unlock anything that now qualifies, paying its configured tokens/reputation once. */
    public static function evaluate(User $user): void
    {
        if (! config('rewards.enabled', true)) {
            return;
        }

        $stats = static::stats($user);

        foreach (static::definitions() as $definition) {
            [$progress, $goal, $meets] = static::measure($definition, $stats);

            if (! $meets || $progress < $goal) {
                continue;
            }

            static::unlock($user, $definition);
        }
    }

    /** Used by organiser recognition when a hand-picked badge is specified. */
    public static function unlockByKey(User $user, string $key): void
    {
        $definition = AchievementDefinition::where('key', $key)->first()
            ?? static::definitions()->firstWhere('key', $key);

        if ($definition !== null) {
            static::unlock($user, $definition);
        }
    }

    private static function unlock(User $user, AchievementDefinition $definition): void
    {
        if (UserAchievement::where('user_id', $user->id)->where('achievement_id', $definition->id)->exists()) {
            return;
        }

        try {
            UserAchievement::create([
                'user_id' => $user->id,
                'achievement_id' => $definition->id,
                'unlocked_at' => now(),
            ]);
        } catch (QueryException $e) {
            // Concurrent evaluator already inserted it.
            return;
        }

        if ($definition->tokens > 0) {
            RewardService::earn(
                $user,
                (int) $definition->tokens,
                'Achievement: '.$definition->name,
                AchievementDefinition::class,
                (int) $definition->id,
                'achievement:'.$definition->id.':'.$user->id,
                ['achievement_key' => $definition->key]
            );
        }

        if ($definition->reputation_points > 0) {
            RewardService::recordReputation(
                $user,
                'achievement:'.$definition->key,
                (int) $definition->reputation_points,
                AchievementDefinition::class,
                (int) $definition->id
            );
        }
    }

    /**
     * Everything the profile and rewards dashboard show about a user's badges.
     * Locked badges keep their measured progress so the app can render a bar.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function forUser(User $user): array
    {
        $stats = static::stats($user);
        $unlocked = UserAchievement::where('user_id', $user->id)->get()->keyBy('achievement_id');

        return static::definitions()->map(function (AchievementDefinition $definition) use ($stats, $unlocked) {
            [$progress, $goal, $meets] = static::measure($definition, $stats);
            $row = $unlocked->get($definition->id);

            return [
                'key' => $definition->key,
                'name' => $definition->name,
                'description' => $definition->description,
                'category' => $definition->category,
                'artwork' => $definition->artwork,
                'tokens' => (int) $definition->tokens,
                'reputation_points' => (int) $definition->reputation_points,
                'earned' => $row !== null,
                'unlocked_at' => optional($row?->unlocked_at)->toIso8601String(),
                'progress' => min($progress, $goal),
                'goal' => $goal,
                'progress_percent' => $goal > 0 ? round(min(1, $progress / $goal) * 100) : 100,
                'qualifies' => $meets,
            ];
        })->values()->all();
    }

    /**
     * Counts pulled from records. One pass per evaluation keeps a badge from
     * depending on anything the user cannot prove.
     *
     * @return array<string,mixed>
     */
    public static function stats(User $user): array
    {
        $attendedEventIds = TicketCheckIn::where('user_id', $user->id)
            ->distinct()
            ->pluck('event_id');

        $categoryCounts = $attendedEventIds->isEmpty()
            ? collect()
            : Event::whereIn('id', $attendedEventIds)
                ->selectRaw('LOWER(category) as category_key, COUNT(DISTINCT id) as aggregate')
                ->whereNotNull('category')
                ->groupBy('category_key')
                ->pluck('aggregate', 'category_key');

        $communityConversationIds = ConversationParticipant::where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->whereHas('conversation', fn ($q) => $q->whereNotNull('event_id')->whereNull('match_id'))
            ->pluck('conversation_id');

        $communityMessages = $communityConversationIds->isEmpty()
            ? 0
            : Message::whereIn('conversation_id', $communityConversationIds)
                ->where('sender_id', $user->id)
                ->count();

        $communityDays = $communityConversationIds->isEmpty()
            ? 0
            : Message::whereIn('conversation_id', $communityConversationIds)
                ->where('sender_id', $user->id)
                ->selectRaw('DATE(created_at) as activity_day')
                ->distinct()
                ->pluck('activity_day')
                ->count();

        $reactionsReceived = (int) DB::table('message_reactions')
            ->join('messages', 'messages.id', '=', 'message_reactions.message_id')
            ->where('messages.sender_id', $user->id)
            ->whereNull('messages.deleted_at')
            ->count();

        return [
            'attendance_count' => $attendedEventIds->count(),
            'attendance_categories' => $categoryCounts->count(),
            'attendance_by_category' => $categoryCounts->all(),
            'community_count' => $communityConversationIds->count(),
            'community_messages' => $communityMessages,
            'community_days' => $communityDays,
            'reactions_received' => $reactionsReceived,
            'event_trends' => $user->trends()->whereNotNull('event_id')->count(),
            'postcards' => Postcard::where('user_id', $user->id)->count(),
            'recommendation_conversions' => EventRecommendation::where('referrer_id', $user->id)->whereNotNull('converted_at')->count(),
            'organizer_awards' => OrganizerAward::where('user_id', $user->id)->count(),
            'wishlist_gifts_sent' => TicketPurchase::where('gifted_by_user_id', $user->id)
                ->where('status', 'paid')
                ->whereNotNull('wishlist_item_id')
                ->count(),
            'reputation_score' => (int) $user->reputation_score,
        ];
    }

    /**
     * @return array{0:int,1:int,2:bool} progress, goal, meets every condition
     */
    private static function measure(AchievementDefinition $definition, array $stats): array
    {
        $goal = max(1, (int) $definition->param('count', 1));

        switch ($definition->criteria_type) {
            case 'attendance_count':
                return [min((int) $stats['attendance_count'], $goal), $goal, (int) $stats['attendance_count'] >= $goal];

            case 'attendance_in_category':
                $category = strtolower((string) $definition->param('category', ''));
                $count = (int) ($stats['attendance_by_category'][$category] ?? 0);

                return [min($count, $goal), $goal, $count >= $goal];

            case 'attendance_categories':
                return [min((int) $stats['attendance_categories'], $goal), $goal, (int) $stats['attendance_categories'] >= $goal];

            case 'community_count':
                return [min((int) $stats['community_count'], $goal), $goal, (int) $stats['community_count'] >= $goal];

            case 'community_messages':
                $requiredDays = (int) $definition->param('distinct_days', 0);
                $count = (int) $stats['community_messages'];

                return [
                    min($count, $goal),
                    $goal,
                    $count >= $goal && (int) $stats['community_days'] >= $requiredDays,
                ];

            case 'reactions_received':
                return [min((int) $stats['reactions_received'], $goal), $goal, (int) $stats['reactions_received'] >= $goal];

            case 'event_trends':
                return [min((int) $stats['event_trends'], $goal), $goal, (int) $stats['event_trends'] >= $goal];

            case 'postcards':
                return [min((int) $stats['postcards'], $goal), $goal, (int) $stats['postcards'] >= $goal];

            case 'recommendation_conversions':
                return [min((int) $stats['recommendation_conversions'], $goal), $goal, (int) $stats['recommendation_conversions'] >= $goal];

            case 'organizer_awards':
                return [min((int) $stats['organizer_awards'], $goal), $goal, (int) $stats['organizer_awards'] >= $goal];

            case 'wishlist_gifts_sent':
                return [min((int) $stats['wishlist_gifts_sent'], $goal), $goal, (int) $stats['wishlist_gifts_sent'] >= $goal];

            case 'reputation_score':
                return [min((int) $stats['reputation_score'], $goal), $goal, (int) $stats['reputation_score'] >= $goal];

            default:
                return [0, $goal, false];
        }
    }
}
