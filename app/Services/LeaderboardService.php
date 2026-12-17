<?php

namespace App\Services;

use App\Models\Message;
use App\Models\Postcard;
use App\Models\ReputationEvent;
use App\Models\TicketCheckIn;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Leaderboards read from stored activity over a configurable window.
 * Users who turned leaderboard visibility off are excluded everywhere,
 * including from another user's "my rank" lookup.
 */
class LeaderboardService
{
    public const CATEGORIES = ['reputation', 'verified_events', 'community', 'creators'];

    public const SCOPES = ['global', 'friends', 'following', 'followers'];

    /** @return array<string,int|null> period key => days back (null = all time) */
    public static function periods(): array
    {
        $configured = (array) config('rewards.leaderboards.periods', []);

        if ($configured !== []) {
            return $configured;
        }

        return ['7d' => 7, '30d' => 30, 'all' => null];
    }

    public static function defaultPeriod(): string
    {
        $default = (string) config('rewards.leaderboards.default_period', 'all');

        return array_key_exists($default, static::periods()) ? $default : (string) array_key_first(static::periods());
    }

    /**
     * @return array{category:string, period:string, scope:string, circle_count:int|null, leaders:array<int,array<string,mixed>>, me:array<string,mixed>}
     */
    public static function leaderboard(User $viewer, string $category, ?string $period, int $limit = 20, string $scope = 'global'): array
    {
        $periods = static::periods();
        $period = $period !== null && array_key_exists($period, $periods) ? $period : static::defaultPeriod();
        $scope = in_array($scope, self::SCOPES, true) ? $scope : 'global';
        $days = $periods[$period];
        $since = $days === null ? null : now()->subDays((int) $days);

        if ($scope !== 'global') {
            return static::scopedLeaderboard($viewer, $category, $period, $since, $limit, $scope);
        }

        $rows = static::rankedRows($category, $since, $limit);

        $userIds = collect($rows)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $users = User::whereIn('id', $userIds)->get()->keyBy('id');
        $levels = AchievementService::levels();

        $leaders = [];
        $rank = 0;

        foreach ($rows as $row) {
            $user = $users->get((int) $row->user_id);

            if ($user === null) {
                continue;
            }

            $rank++;
            $level = $levels->filter(fn ($item) => $item->min_score <= (int) $user->reputation_score)->last();

            $leaders[] = [
                'rank' => $rank,
                'metric' => (int) $row->metric,
                'user' => [
                    'id' => $user->id,
                    'full_name' => $user->full_name,
                    'username' => $user->username,
                    'avatar' => $user->getProfilePhotoUrlAttribute(),
                ],
                'level' => $level?->name,
                'level_key' => $level?->key,
            ];
        }

        return [
            'category' => $category,
            'period' => $period,
            'scope' => 'global',
            'circle_count' => null,
            'leaders' => $leaders,
            'me' => static::me($viewer, $category, $since),
        ];
    }

    /**
     * Scoped leaderboard for friends (mutual follows), following, or followers.
     * Includes the viewer alongside their connections so they can compare ranks directly.
     *
     * @return array{category:string, period:string, scope:string, circle_count:int, leaders:array<int,array<string,mixed>>, me:array<string,mixed>}
     */
    private static function scopedLeaderboard(
        User $viewer,
        string $category,
        string $period,
        ?Carbon $since,
        int $limit,
        string $scope
    ): array {
        $otherIds = static::resolveCircleUserIds($viewer, $scope);
        $circleCount = count($otherIds);

        if ($circleCount === 0) {
            return [
                'category' => $category,
                'period' => $period,
                'scope' => $scope,
                'circle_count' => 0,
                'leaders' => [],
                'me' => [
                    'listed' => (bool) $viewer->show_on_leaderboards,
                    'rank' => null,
                    'metric' => static::metricForUser($viewer, $category, $since),
                ],
            ];
        }

        $poolIds = array_values(array_unique(array_merge([$viewer->id], $otherIds)));

        $visibleUsers = User::whereIn('id', $poolIds)
            ->where('show_on_leaderboards', true)
            ->get()
            ->keyBy('id');

        $visibleIds = $visibleUsers->keys()->map(fn ($id) => (int) $id)->all();

        $metricsByUser = [];
        if ($visibleIds !== []) {
            $query = match ($category) {
                'verified_events' => static::verifiedEventsQuery($since)->whereIn('user_id', $visibleIds),
                'community' => static::communityQuery($since)->whereIn('messages.sender_id', $visibleIds),
                'creators' => static::creatorsQuery($since)->whereIn('user_id', $visibleIds),
                default => $since === null
                    ? User::query()
                        ->whereIn('id', $visibleIds)
                        ->selectRaw('users.id as user_id, users.reputation_score as metric')
                    : static::reputationQuery($since)->whereIn('user_id', $visibleIds),
            };

            foreach ($query->get() as $row) {
                $metricsByUser[(int) $row->user_id] = max(0, (int) $row->metric);
            }
        }

        $ranked = $visibleUsers->values()->map(function (User $u) use ($metricsByUser) {
            return [
                'user' => $u,
                'metric' => $metricsByUser[(int) $u->id] ?? 0,
            ];
        })->sort(function (array $a, array $b) {
            if ($b['metric'] !== $a['metric']) {
                return $b['metric'] <=> $a['metric'];
            }
            $scoreDiff = (int) $b['user']->reputation_score <=> (int) $a['user']->reputation_score;
            if ($scoreDiff !== 0) {
                return $scoreDiff;
            }

            return (int) $a['user']->id <=> (int) $b['user']->id;
        })->values();

        $levels = AchievementService::levels();
        $leaders = [];
        $meRank = null;
        $meMetric = static::metricForUser($viewer, $category, $since);

        foreach ($ranked as $idx => $entry) {
            /** @var User $user */
            $user = $entry['user'];
            $rank = $idx + 1;

            if ((int) $user->id === (int) $viewer->id) {
                $meRank = $rank;
                $meMetric = (int) $entry['metric'];
            }

            if (count($leaders) < $limit) {
                $level = $levels->filter(fn ($item) => $item->min_score <= (int) $user->reputation_score)->last();
                $leaders[] = [
                    'rank' => $rank,
                    'metric' => (int) $entry['metric'],
                    'user' => [
                        'id' => $user->id,
                        'full_name' => $user->full_name,
                        'username' => $user->username,
                        'avatar' => $user->getProfilePhotoUrlAttribute(),
                    ],
                    'level' => $level?->name,
                    'level_key' => $level?->key,
                ];
            }
        }

        return [
            'category' => $category,
            'period' => $period,
            'scope' => $scope,
            'circle_count' => $circleCount,
            'leaders' => $leaders,
            'me' => [
                'listed' => (bool) $viewer->show_on_leaderboards,
                'rank' => $viewer->show_on_leaderboards ? $meRank : null,
                'metric' => $viewer->show_on_leaderboards ? $meMetric : 0,
            ],
        ];
    }

    /**
     * Resolve user IDs in the viewer's requested social circle, excluding blocked accounts.
     *
     * @return array<int, int>
     */
    private static function resolveCircleUserIds(User $viewer, string $scope): array
    {
        $rawIds = match ($scope) {
            'friends' => collect($viewer->friendIds())->all(),
            'following' => $viewer->following()->pluck('following_id')->all(),
            'followers' => $viewer->followers()->pluck('follower_id')->all(),
            default => [],
        };

        if ($rawIds === []) {
            return [];
        }

        $blocked = $viewer->blockedUsers()->pluck('users.id')
            ->merge($viewer->blockedByUsers()->pluck('users.id'))
            ->map(fn ($id) => (int) $id)
            ->flip();

        return collect($rawIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id !== (int) $viewer->id && ! $blocked->has($id))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return \Illuminate\Support\Collection<int, object>
     */
    private static function rankedRows(string $category, ?Carbon $since, int $limit): \Illuminate\Support\Collection
    {
        $rows = match ($category) {
            'verified_events' => static::verifiedEventsQuery($since),
            'community' => static::communityQuery($since),
            'creators' => static::creatorsQuery($since),
            default => static::reputationQuery($since),
        };

        $rows = $rows->orderByDesc('metric')->limit(max($limit * 3, 50))->get();

        $visibleIds = User::whereIn('id', $rows->pluck('user_id'))
            ->where('show_on_leaderboards', true)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        return $rows
            ->filter(fn ($row) => $visibleIds->has((int) $row->user_id) && (int) $row->metric > 0)
            ->take($limit)
            ->values();
    }

    private static function reputationQuery(?Carbon $since)
    {
        if ($since === null) {
            return User::query()
                ->where('show_on_leaderboards', true)
                ->where('reputation_score', '>', 0)
                ->selectRaw('users.id as user_id, users.reputation_score as metric');
        }

        return ReputationEvent::query()
            ->where('created_at', '>=', $since)
            ->selectRaw('user_id, SUM(points) as metric')
            ->groupBy('user_id');
    }

    private static function verifiedEventsQuery(?Carbon $since)
    {
        return TicketCheckIn::query()
            ->when($since !== null, fn ($q) => $q->where('checked_in_at', '>=', $since))
            ->selectRaw('user_id, COUNT(DISTINCT event_id) as metric')
            ->groupBy('user_id');
    }

    private static function communityQuery(?Carbon $since)
    {
        return Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->whereNull('conversations.match_id')
            ->whereNotNull('conversations.event_id')
            ->whereNull('messages.deleted_at')
            ->when($since !== null, fn ($q) => $q->where('messages.created_at', '>=', $since))
            ->selectRaw('messages.sender_id as user_id, COUNT(*) as metric')
            ->groupBy('messages.sender_id');
    }

    private static function creatorsQuery(?Carbon $since)
    {
        return Postcard::query()
            ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))
            ->selectRaw('user_id, COUNT(*) as metric')
            ->groupBy('user_id');
    }

    private static function metricForUser(User $viewer, string $category, ?Carbon $since): int
    {
        return match ($category) {
            'verified_events' => (int) TicketCheckIn::where('user_id', $viewer->id)
                ->when($since !== null, fn ($q) => $q->where('checked_in_at', '>=', $since))
                ->distinct()
                ->count('event_id'),
            'community' => (int) Message::query()
                ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
                ->whereNull('conversations.match_id')
                ->whereNotNull('conversations.event_id')
                ->whereNull('messages.deleted_at')
                ->where('messages.sender_id', $viewer->id)
                ->when($since !== null, fn ($q) => $q->where('messages.created_at', '>=', $since))
                ->count(),
            'creators' => (int) Postcard::where('user_id', $viewer->id)
                ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))
                ->count(),
            default => $since === null
                ? (int) $viewer->reputation_score
                : (int) ReputationEvent::where('user_id', $viewer->id)->where('created_at', '>=', $since)->sum('points'),
        };
    }

    /**
     * The viewer's own metric and rank, even when they are outside the top slice.
     *
     * @return array{listed:bool, rank:int|null, metric:int}
     */
    private static function me(User $viewer, string $category, ?Carbon $since): array
    {
        if (! $viewer->show_on_leaderboards) {
            return ['listed' => false, 'rank' => null, 'metric' => 0];
        }

        $metric = static::metricForUser($viewer, $category, $since);

        $rank = null;

        if ($metric > 0) {
            $rank = 1 + static::countHigher($category, $since, $metric);
        }

        return ['listed' => true, 'rank' => $rank, 'metric' => $metric];
    }

    /** How many visible users scored strictly above this metric. */
    private static function countHigher(string $category, ?Carbon $since, int $metric): int
    {
        if ($category === 'reputation' && $since === null) {
            return User::where('show_on_leaderboards', true)
                ->where('reputation_score', '>', $metric)
                ->count();
        }

        $ids = match ($category) {
            'verified_events' => TicketCheckIn::query()
                ->when($since !== null, fn ($q) => $q->where('checked_in_at', '>=', $since))
                ->selectRaw('user_id, COUNT(DISTINCT event_id) as metric')
                ->groupBy('user_id')
                ->havingRaw('COUNT(DISTINCT event_id) > ?', [$metric])
                ->pluck('user_id'),
            'community' => Message::query()
                ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
                ->whereNull('conversations.match_id')
                ->whereNotNull('conversations.event_id')
                ->whereNull('messages.deleted_at')
                ->when($since !== null, fn ($q) => $q->where('messages.created_at', '>=', $since))
                ->selectRaw('messages.sender_id as user_id, COUNT(*) as metric')
                ->groupBy('messages.sender_id')
                ->havingRaw('COUNT(*) > ?', [$metric])
                ->pluck('user_id'),
            'creators' => Postcard::query()
                ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))
                ->selectRaw('user_id, COUNT(*) as metric')
                ->groupBy('user_id')
                ->havingRaw('COUNT(*) > ?', [$metric])
                ->pluck('user_id'),
            default => ReputationEvent::query()
                ->where('created_at', '>=', $since)
                ->selectRaw('user_id, SUM(points) as metric')
                ->groupBy('user_id')
                ->havingRaw('SUM(points) > ?', [$metric])
                ->pluck('user_id'),
        };

        return User::whereIn('id', $ids)
            ->where('show_on_leaderboards', true)
            ->count();
    }
}
