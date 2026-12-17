<?php

namespace App\Services;

use App\Models\Event;
use App\Models\FeedSignal;
use App\Models\Like;
use App\Models\OrganizerFollower;
use App\Models\Postcard;
use App\Models\PulseStream;
use App\Models\SavedEvent;
use App\Models\TicketPurchase;
use App\Models\Trend;
use App\Models\User;
use App\Models\UserFollow;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-stage personalized feed ranking engine for Akavaako Events, Trends, and Postcards.
 *
 * Pipeline:
 *   1. Viewer Interest Profile (5-min cache): social graph (follows, mutuals, recent DM partners,
 *      followed organizers), category & hashtag affinity, city preference, friends-going counts,
 *      live PULSE events, and negative/seen signals from `feed_signals`.
 *   2. Multi-signal scoring: relationship affinity + weighted engagement with gravity time-decay
 *      + topic/location match + Akavaako advantages (friends going, event urgency, live PULSE)
 *      + seen/skip demotion.
 *   3. Diversity & exploration re-ranking: creator/event sliding-window caps + out-of-network
 *      breakout injection every 5th slot.
 */
class FeedRankingService
{
    private const PROFILE_TTL_SECONDS = 300;
    private static ?bool $hasFeedSignalsTable = null;

    public function invalidateViewerProfile(int $userId): void
    {
        Cache::forget("feed:profile:{$userId}");
    }

    /**
     * Rank a candidate pool of upcoming Events and return a standard paginator.
     *
     * @param  Collection<int, Event>  $candidates
     */
    public function rankEvents(
        Collection $candidates,
        ?User $viewer,
        int $page,
        int $perPage,
        string $mode = 'for_you'
    ): LengthAwarePaginator {
        $profile = $this->viewerProfile($viewer);
        $liveEventIds = $this->livePulseEventIds();
        $notInterested = array_flip($profile['not_interested'][FeedSignal::ENTITY_EVENT] ?? []);
        $seen = array_flip($profile['seen'][FeedSignal::ENTITY_EVENT] ?? []);
        $skipped = array_flip($profile['skipped'][FeedSignal::ENTITY_EVENT] ?? []);
        $followedOrgs = array_flip($profile['followed_organizer_ids']);
        $friendsGoingMap = $profile['friends_going_by_event'];

        $scored = [];
        foreach ($candidates as $event) {
            $id = (int) $event->id;
            if (isset($notInterested[$id])) {
                continue;
            }

            $likes = (int) ($event->likes_count ?? 0);
            $comments = (int) ($event->comments_count ?? 0);
            $saves = (int) ($event->saves_count ?? 0);
            $shares = (int) ($event->shares_count ?? 0);
            $engagement = ($likes * 1.0) + ($comments * 2.5) + ($saves * 4.0) + ($shares * 5.0);

            $ageHours = $event->created_at ? max(0.25, $event->created_at->diffInMinutes(now()) / 60.0) : 24.0;
            $velocity = (log(1.0 + $engagement) * 24.0) / pow($ageHours + 2.0, 1.25);

            $score = $velocity;
            $reason = null;
            $reasonPriority = 0;

            $isLive = isset($liveEventIds[$id]);
            if ($isLive) {
                $score += 24.0;
                $reason = 'Live PULSE now';
                $reasonPriority = 100;
            }

            $friendsGoing = (int) ($friendsGoingMap[$id] ?? 0);
            if ($friendsGoing > 0) {
                $score += min(45.0, $friendsGoing * 15.0);
                if ($reasonPriority < 90) {
                    $reason = $friendsGoing === 1 ? '1 friend going' : "{$friendsGoing} friends going";
                    $reasonPriority = 90;
                }
            }

            // Event countdown urgency curve (unique advantage over generic social feeds).
            if ($event->event_date) {
                $hoursUntil = now()->diffInHours($event->event_date, false);
                if ($hoursUntil >= -6 && $hoursUntil <= 48) {
                    $score += 18.0;
                    if ($reasonPriority < 70) {
                        $reason = $hoursUntil <= 18 ? 'Happening today' : 'Happening soon';
                        $reasonPriority = 70;
                    }
                } elseif ($hoursUntil > 48 && $hoursUntil <= 168) {
                    $score += 10.0;
                    if ($reasonPriority < 45) {
                        $reason = 'This week';
                        $reasonPriority = 45;
                    }
                } elseif ($hoursUntil > 168 && $hoursUntil <= 504) {
                    $score += 4.0;
                }
            }

            $inNetwork = false;
            if ($mode === 'for_you') {
                // Followed organizer boost.
                if ($event->organizer_id && isset($followedOrgs[(int) $event->organizer_id])) {
                    $score += 20.0;
                    $inNetwork = true;
                    if ($reasonPriority < 75) {
                        $reason = 'Organizer you follow';
                        $reasonPriority = 75;
                    }
                }

                // Category affinity boost.
                $catKey = mb_strtolower(trim((string) ($event->category ?? '')));
                if ($catKey !== '' && isset($profile['top_categories'][$catKey])) {
                    $score += min(18.0, $profile['top_categories'][$catKey] * 3.0);
                    if ($reasonPriority < 60) {
                        $reason = 'Because you like '.$event->category;
                        $reasonPriority = 60;
                    }
                }

                // City / location affinity boost.
                $cityKey = mb_strtolower(trim((string) ($event->city ?: $event->location ?: '')));
                if ($cityKey !== '' && $this->matchesPreferredCity($cityKey, $profile['preferred_cities'])) {
                    $score += 10.0;
                    if ($reasonPriority < 50 && $event->city) {
                        $reason = 'Popular in '.$event->city;
                        $reasonPriority = 50;
                    }
                }
            }

            if ($event->isBoostActive()) {
                $score += 10.0;
            }
            if ($event->isHot()) {
                $score += 8.0;
                if ($reasonPriority < 40) {
                    $reason = 'Trending now';
                    $reasonPriority = 40;
                }
            }

            // Seen & quick-skip demotion so every refresh surfaces fresh content.
            if (isset($skipped[$id])) {
                $score *= 0.25;
            } elseif (isset($seen[$id])) {
                $score *= 0.40;
            }

            $event->setAttribute('friends_going_count', $friendsGoing);
            $event->setAttribute('feed_reason', $reason);

            $scored[] = [
                'item' => $event,
                'score' => $score,
                'velocity' => $velocity,
                'creator_key' => 'org:'.($event->organizer_id ?? '0'),
                'event_key' => 'event:'.$id,
                'in_network' => $inNetwork || $friendsGoing > 0,
            ];
        }

        $ordered = $this->applyDiversityRerank($scored, $mode === 'for_you');

        return $this->paginateCollection($ordered, $page, $perPage);
    }

    /**
     * Rank a candidate pool of Trends and return a standard paginator.
     *
     * @param  Collection<int, Trend>  $candidates
     */
    public function rankTrends(
        Collection $candidates,
        ?User $viewer,
        int $page,
        int $perPage,
        string $mode = 'for_you'
    ): LengthAwarePaginator {
        $profile = $this->viewerProfile($viewer);
        $liveEventIds = $this->livePulseEventIds();
        $notInterested = array_flip($profile['not_interested'][FeedSignal::ENTITY_TREND] ?? []);
        $seen = array_flip($profile['seen'][FeedSignal::ENTITY_TREND] ?? []);
        $skipped = array_flip($profile['skipped'][FeedSignal::ENTITY_TREND] ?? []);
        $following = array_flip($profile['following_ids']);
        $mutuals = array_flip($profile['mutual_ids']);
        $dmPartners = array_flip($profile['dm_partner_ids']);
        $friendsGoingMap = $profile['friends_going_by_event'];

        $scored = [];
        foreach ($candidates as $trend) {
            $id = (int) $trend->id;
            if (isset($notInterested[$id])) {
                continue;
            }

            $authorId = (int) ($trend->user_id ?? 0);
            $likes = (int) ($trend->likes_count ?? 0);
            $comments = (int) ($trend->comments_count ?? 0);
            $saves = (int) ($trend->saves_count ?? 0);
            $shares = (int) ($trend->shares_count ?? 0);
            $views = (int) ($trend->views_count ?? 0);

            $engagement = ($likes * 1.0) + ($comments * 2.5) + ($saves * 4.0) + ($shares * 5.0) + ($views * 0.08);
            $ageHours = $trend->created_at ? max(0.25, $trend->created_at->diffInMinutes(now()) / 60.0) : 24.0;
            $velocity = (log(1.0 + $engagement) * 26.0) / pow($ageHours + 2.0, 1.35);

            $score = $velocity;
            $reason = null;
            $reasonPriority = 0;
            $inNetwork = false;

            // Relationship affinity (Instagram's strongest signal).
            if ($authorId > 0) {
                if (isset($dmPartners[$authorId])) {
                    $score += 30.0;
                    $inNetwork = true;
                    $reason = 'From your close circle';
                    $reasonPriority = 85;
                } elseif (isset($mutuals[$authorId])) {
                    $score += 22.0;
                    $inNetwork = true;
                    $reason = 'From a mutual friend';
                    $reasonPriority = 80;
                } elseif (isset($following[$authorId])) {
                    $score += 15.0;
                    $inNetwork = true;
                    $reason = 'Following';
                    $reasonPriority = 70;
                }
            }

            // Linked event live PULSE or friends going boost.
            $eventId = $trend->event_id ? (int) $trend->event_id : null;
            $friendsGoing = $eventId ? (int) ($friendsGoingMap[$eventId] ?? 0) : 0;
            if ($eventId && isset($liveEventIds[$eventId])) {
                $score += 22.0;
                $reason = 'Live event right now';
                $reasonPriority = 95;
            }
            if ($friendsGoing > 0) {
                $score += min(36.0, $friendsGoing * 12.0);
                if ($reasonPriority < 90) {
                    $reason = $friendsGoing === 1 ? '1 friend going' : "{$friendsGoing} friends going";
                    $reasonPriority = 90;
                }
            }

            // Hashtag affinity match.
            if ($trend->relationLoaded('hashtags') && ! empty($profile['top_hashtags'])) {
                $tagBoost = 0.0;
                $matchedTag = null;
                foreach ($trend->hashtags as $h) {
                    $tagKey = mb_strtolower((string) $h->tag);
                    if (isset($profile['top_hashtags'][$tagKey])) {
                        $tagBoost += min(10.0, $profile['top_hashtags'][$tagKey] * 2.5);
                        $matchedTag ??= '#'.$h->tag;
                    }
                }
                if ($tagBoost > 0) {
                    $score += min(24.0, $tagBoost);
                    if ($reasonPriority < 60 && $matchedTag) {
                        $reason = 'Because you follow '.$matchedTag;
                        $reasonPriority = 60;
                    }
                }
            }

            // Location match.
            $locKey = mb_strtolower(trim((string) ($trend->location ?? '')));
            if ($locKey !== '' && $this->matchesPreferredCity($locKey, $profile['preferred_cities'])) {
                $score += 8.0;
                if ($reasonPriority < 50) {
                    $reason = 'Trending near you';
                    $reasonPriority = 50;
                }
            }

            // Editorial / boost / rich video signal.
            if ($trend->is_editors_pick) {
                $score += 14.0;
                if ($reasonPriority < 45) {
                    $reason = "Editor's pick";
                    $reasonPriority = 45;
                }
            }
            if ((int) ($trend->boost_level ?? 0) > 0) {
                $score += min(14.0, (int) $trend->boost_level * 4.0);
            }
            if ($trend->relationLoaded('media') && $trend->media->contains(fn ($m) => $m->type === 'video')) {
                $score += 4.0;
            }

            if ($reason === null && $velocity >= 14.0) {
                $reason = 'Trending now';
            }

            // Seen / skip demotion.
            if (isset($skipped[$id])) {
                $score *= 0.20;
            } elseif (isset($seen[$id])) {
                $score *= 0.35;
            }

            $trend->setAttribute('friends_going_count', $friendsGoing);
            $trend->setAttribute('feed_reason', $reason);

            $scored[] = [
                'item' => $trend,
                'score' => $score,
                'velocity' => $velocity,
                'creator_key' => 'user:'.$authorId,
                'event_key' => $eventId ? 'event:'.$eventId : null,
                'in_network' => $inNetwork,
            ];
        }

        $ordered = $this->applyDiversityRerank($scored, $mode === 'for_you');

        return $this->paginateCollection($ordered, $page, $perPage);
    }

    /**
     * Rank a candidate pool of Postcards and return a standard paginator.
     *
     * @param  Collection<int, Postcard>  $candidates
     */
    public function rankPostcards(
        Collection $candidates,
        ?User $viewer,
        int $page,
        int $perPage,
        string $mode = 'for_you'
    ): LengthAwarePaginator {
        $profile = $this->viewerProfile($viewer);
        $notInterested = array_flip($profile['not_interested'][FeedSignal::ENTITY_POSTCARD] ?? []);
        $seen = array_flip($profile['seen'][FeedSignal::ENTITY_POSTCARD] ?? []);
        $skipped = array_flip($profile['skipped'][FeedSignal::ENTITY_POSTCARD] ?? []);
        $following = array_flip($profile['following_ids']);
        $mutuals = array_flip($profile['mutual_ids']);
        $dmPartners = array_flip($profile['dm_partner_ids']);

        $scored = [];
        foreach ($candidates as $postcard) {
            $id = (int) $postcard->id;
            if (isset($notInterested[$id])) {
                continue;
            }

            $authorId = (int) ($postcard->user_id ?? 0);
            $likes = (int) ($postcard->likes_count ?? 0);
            $comments = (int) ($postcard->comments_count ?? 0);
            $reposts = (int) ($postcard->reposts_count ?? 0);
            $views = (int) ($postcard->views_count ?? 0);

            $engagement = ($likes * 1.0) + ($comments * 2.5) + ($reposts * 4.5) + ($views * 0.08);
            $ageHours = $postcard->created_at ? max(0.25, $postcard->created_at->diffInMinutes(now()) / 60.0) : 24.0;
            $velocity = (log(1.0 + $engagement) * 24.0) / pow($ageHours + 1.5, 1.40);

            $score = $velocity;
            $reason = null;
            $reasonPriority = 0;
            $inNetwork = false;

            if ($authorId > 0) {
                if (isset($dmPartners[$authorId])) {
                    $score += 32.0;
                    $inNetwork = true;
                    $reason = 'From your close circle';
                    $reasonPriority = 85;
                } elseif (isset($mutuals[$authorId])) {
                    $score += 24.0;
                    $inNetwork = true;
                    $reason = 'From a mutual friend';
                    $reasonPriority = 80;
                } elseif (isset($following[$authorId])) {
                    $score += 16.0;
                    $inNetwork = true;
                    $reason = 'Following';
                    $reasonPriority = 70;
                }
            }

            if ($postcard->verified_attendance) {
                $score += 10.0;
                if ($reasonPriority < 65) {
                    $reason = 'Verified at event';
                    $reasonPriority = 65;
                }
            }

            if ($postcard->relationLoaded('hashtags') && ! empty($profile['top_hashtags'])) {
                $tagBoost = 0.0;
                $matchedTag = null;
                foreach ($postcard->hashtags as $h) {
                    $tagKey = mb_strtolower((string) $h->tag);
                    if (isset($profile['top_hashtags'][$tagKey])) {
                        $tagBoost += min(10.0, $profile['top_hashtags'][$tagKey] * 2.5);
                        $matchedTag ??= '#'.$h->tag;
                    }
                }
                if ($tagBoost > 0) {
                    $score += min(20.0, $tagBoost);
                    if ($reasonPriority < 55 && $matchedTag) {
                        $reason = 'Because you follow '.$matchedTag;
                        $reasonPriority = 55;
                    }
                }
            }

            if (isset($skipped[$id])) {
                $score *= 0.25;
            } elseif (isset($seen[$id])) {
                $score *= 0.40;
            }

            $postcard->setAttribute('feed_reason', $reason);

            $scored[] = [
                'item' => $postcard,
                'score' => $score,
                'velocity' => $velocity,
                'creator_key' => 'user:'.$authorId,
                'event_key' => $postcard->event_id ? 'event:'.$postcard->event_id : null,
                'in_network' => $inNetwork,
            ];
        }

        $ordered = $this->applyDiversityRerank($scored, $mode === 'for_you');

        return $this->paginateCollection($ordered, $page, $perPage);
    }

    /**
     * Stage 3: Diversity re-ranking + out-of-network breakout exploration injection.
     *
     * @param  array<int, array{item: mixed, score: float, velocity: float, creator_key: string, event_key: ?string, in_network: bool}>  $scored
     * @return Collection<int, mixed>
     */
    private function applyDiversityRerank(array $scored, bool $injectExploration): Collection
    {
        if (count($scored) <= 1) {
            return collect(array_map(fn ($row) => $row['item'], $scored));
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);

        // Separate a small pool of high-velocity out-of-network discovery items.
        $discoveryPool = [];
        if ($injectExploration) {
            $outOfNetwork = array_values(array_filter($scored, fn ($row) => ! $row['in_network'] && $row['velocity'] > 0));
            usort($outOfNetwork, fn ($a, $b) => $b['velocity'] <=> $a['velocity']);
            $discoveryPool = array_slice($outOfNetwork, 0, 12);
        }

        $result = [];
        $usedObjIds = [];
        $recentCreators = [];
        $recentEvents = [];
        $deferred = [];

        $pickRow = function (array $row) use (&$result, &$usedObjIds, &$recentCreators, &$recentEvents): void {
            $objId = spl_object_id($row['item']);
            if (isset($usedObjIds[$objId])) {
                return;
            }
            $usedObjIds[$objId] = true;
            $result[] = $row['item'];
            $recentCreators[] = $row['creator_key'];
            if (count($recentCreators) > 3) {
                array_shift($recentCreators);
            }
            if ($row['event_key']) {
                $recentEvents[] = $row['event_key'];
                if (count($recentEvents) > 2) {
                    array_shift($recentEvents);
                }
            }
        };

        $discoveryIdx = 0;

        foreach ($scored as $row) {
            $objId = spl_object_id($row['item']);
            if (isset($usedObjIds[$objId])) {
                continue;
            }

            // Every 5th slot, inject a high-velocity out-of-network discovery item if available.
            if ($injectExploration && count($result) > 0 && count($result) % 5 === 4) {
                while ($discoveryIdx < count($discoveryPool)) {
                    $cand = $discoveryPool[$discoveryIdx++];
                    $candId = spl_object_id($cand['item']);
                    if (! isset($usedObjIds[$candId]) && ! in_array($cand['creator_key'], $recentCreators, true)) {
                        $pickRow($cand);
                        break;
                    }
                }
            }

            $creatorClash = in_array($row['creator_key'], $recentCreators, true);
            $eventClash = $row['event_key'] !== null && in_array($row['event_key'], $recentEvents, true);

            if ($creatorClash || $eventClash) {
                $deferred[] = $row;
                continue;
            }

            $pickRow($row);
        }

        // Append deferred items at the end so total item count is preserved.
        foreach ($deferred as $row) {
            $pickRow($row);
        }

        return collect($result);
    }

    /**
     * @param  Collection<int, mixed>  $items
     */
    private function paginateCollection(Collection $items, int $page, int $perPage): LengthAwarePaginator
    {
        $page = max(1, $page);
        $perPage = max(1, min(50, $perPage));
        $total = $items->count();
        $slice = $items->forPage($page, $perPage)->values();

        return new LengthAwarePaginator(
            $slice,
            $total,
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()]
        );
    }

    /**
     * @return array{
     *   following_ids: int[],
     *   mutual_ids: int[],
     *   dm_partner_ids: int[],
     *   followed_organizer_ids: int[],
     *   top_categories: array<string, float>,
     *   top_hashtags: array<string, float>,
     *   preferred_cities: string[],
     *   friends_going_by_event: array<int, int>,
     *   seen: array<string, int[]>,
     *   skipped: array<string, int[]>,
     *   not_interested: array<string, int[]>
     * }
     */
    private function viewerProfile(?User $viewer): array
    {
        $empty = [
            'following_ids' => [],
            'mutual_ids' => [],
            'dm_partner_ids' => [],
            'followed_organizer_ids' => [],
            'top_categories' => [],
            'top_hashtags' => [],
            'preferred_cities' => [],
            'friends_going_by_event' => [],
            'seen' => [],
            'skipped' => [],
            'not_interested' => [],
        ];

        if (! $viewer) {
            return $empty;
        }

        return Cache::remember("feed:profile:{$viewer->id}", self::PROFILE_TTL_SECONDS, function () use ($viewer, $empty) {
            $uid = (int) $viewer->id;
            $since90d = now()->subDays(90);

            // 1. Social graph: following, mutuals, recent DM partners, followed organizers.
            $followingIds = UserFollow::where('follower_id', $uid)
                ->pluck('following_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $mutualIds = empty($followingIds)
                ? []
                : UserFollow::where('following_id', $uid)
                    ->whereIn('follower_id', $followingIds)
                    ->pluck('follower_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

            $dmPartnerIds = [];
            try {
                $convIds = DB::table('conversation_participants')
                    ->where('user_id', $uid)
                    ->whereNull('deleted_at')
                    ->pluck('conversation_id')
                    ->all();
                if (! empty($convIds)) {
                    $dmPartnerIds = DB::table('messages')
                        ->whereIn('conversation_id', array_slice($convIds, 0, 50))
                        ->where('sender_id', '!=', $uid)
                        ->where('created_at', '>=', now()->subDays(60))
                        ->distinct()
                        ->pluck('sender_id')
                        ->map(fn ($id) => (int) $id)
                        ->all();
                }
            } catch (\Throwable) {
                $dmPartnerIds = [];
            }

            $followedOrgIds = OrganizerFollower::where('user_id', $uid)
                ->pluck('organizer_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            // 2. Category & city affinity from tickets, saved events, and event likes.
            $categories = [];
            $cities = [];
            if (! empty($viewer->city)) {
                $cities[] = mb_strtolower(trim((string) $viewer->city));
            }
            if (! empty($viewer->location)) {
                $cities[] = mb_strtolower(trim((string) $viewer->location));
            }

            $addEventAffinities = function (array $eventIds, float $weight) use (&$categories, &$cities): void {
                if (empty($eventIds)) {
                    return;
                }
                $rows = Event::whereIn('id', array_slice(array_unique($eventIds), 0, 40))
                    ->get(['category', 'city']);
                foreach ($rows as $row) {
                    $cat = mb_strtolower(trim((string) ($row->category ?? '')));
                    if ($cat !== '') {
                        $categories[$cat] = ($categories[$cat] ?? 0.0) + $weight;
                    }
                    $city = mb_strtolower(trim((string) ($row->city ?? '')));
                    if ($city !== '') {
                        $cities[] = $city;
                    }
                }
            };

            $purchasedEventIds = TicketPurchase::where('user_id', $uid)
                ->where('created_at', '>=', $since90d)
                ->pluck('event_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->all();
            $savedEventIds = SavedEvent::where('user_id', $uid)
                ->where('created_at', '>=', $since90d)
                ->pluck('event_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->all();
            $likedEventIds = Like::where('user_id', $uid)
                ->where('created_at', '>=', $since90d)
                ->pluck('event_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->all();

            $addEventAffinities($purchasedEventIds, 5.0);
            $addEventAffinities($savedEventIds, 3.0);
            $addEventAffinities($likedEventIds, 2.0);

            // 3. Hashtag affinity from liked/saved trends.
            $hashtags = [];
            try {
                $likedTrendIds = DB::table('trend_likes')
                    ->where('user_id', $uid)
                    ->where('created_at', '>=', $since90d)
                    ->orderByDesc('created_at')
                    ->limit(50)
                    ->pluck('trend_id')
                    ->all();
                $savedTrendIds = DB::table('trend_saves')
                    ->where('user_id', $uid)
                    ->where('created_at', '>=', $since90d)
                    ->orderByDesc('created_at')
                    ->limit(50)
                    ->pluck('trend_id')
                    ->all();

                $trendIds = array_values(array_unique(array_merge($likedTrendIds, $savedTrendIds)));
                if (! empty($trendIds)) {
                    $savedSet = array_flip($savedTrendIds);
                    $tagRows = DB::table('hashtag_trend')
                        ->join('hashtags', 'hashtags.id', '=', 'hashtag_trend.hashtag_id')
                        ->whereIn('hashtag_trend.trend_id', $trendIds)
                        ->get(['hashtag_trend.trend_id', 'hashtags.tag']);
                    foreach ($tagRows as $tr) {
                        $tagKey = mb_strtolower((string) $tr->tag);
                        $w = isset($savedSet[$tr->trend_id]) ? 3.5 : 2.0;
                        $hashtags[$tagKey] = ($hashtags[$tagKey] ?? 0.0) + $w;
                    }
                }
            } catch (\Throwable) {
                $hashtags = [];
            }

            // 4. Friends going to upcoming events (tickets + saves by followed users).
            $friendsGoing = [];
            if (! empty($followingIds)) {
                try {
                    $friendSubset = array_slice($followingIds, 0, 200);
                    $ticketCounts = TicketPurchase::whereIn('user_id', $friendSubset)
                        ->where('status', 'paid')
                        ->whereHas('event', fn ($q) => $q->upcoming())
                        ->selectRaw('event_id, COUNT(DISTINCT user_id) as cnt')
                        ->groupBy('event_id')
                        ->pluck('cnt', 'event_id')
                        ->all();
                    foreach ($ticketCounts as $eid => $cnt) {
                        $friendsGoing[(int) $eid] = (int) $cnt;
                    }

                    $saveCounts = SavedEvent::whereIn('user_id', $friendSubset)
                        ->whereHas('event', fn ($q) => $q->upcoming())
                        ->selectRaw('event_id, COUNT(DISTINCT user_id) as cnt')
                        ->groupBy('event_id')
                        ->pluck('cnt', 'event_id')
                        ->all();
                    foreach ($saveCounts as $eid => $cnt) {
                        $friendsGoing[(int) $eid] = max($friendsGoing[(int) $eid] ?? 0, (int) $cnt);
                    }
                } catch (\Throwable) {
                    $friendsGoing = [];
                }
            }

            // 5. Telemetry signals (seen, skipped, not_interested) from feed_signals.
            $seen = [];
            $skipped = [];
            $notInterested = [];
            if ($this->hasSignalsTable()) {
                try {
                    $seenRows = FeedSignal::where('user_id', $uid)
                        ->whereIn('signal', [FeedSignal::SIGNAL_IMPRESSION, FeedSignal::SIGNAL_DWELL, FeedSignal::SIGNAL_WATCH_COMPLETE])
                        ->where('created_at', '>=', now()->subHours(24))
                        ->get(['entity_type', 'entity_id']);
                    foreach ($seenRows as $r) {
                        $seen[$r->entity_type][] = (int) $r->entity_id;
                    }

                    $skipRows = FeedSignal::where('user_id', $uid)
                        ->where('signal', FeedSignal::SIGNAL_SKIP)
                        ->where('created_at', '>=', now()->subDays(7))
                        ->get(['entity_type', 'entity_id']);
                    foreach ($skipRows as $r) {
                        $skipped[$r->entity_type][] = (int) $r->entity_id;
                    }

                    $niRows = FeedSignal::where('user_id', $uid)
                        ->where('signal', FeedSignal::SIGNAL_NOT_INTERESTED)
                        ->get(['entity_type', 'entity_id']);
                    foreach ($niRows as $r) {
                        $notInterested[$r->entity_type][] = (int) $r->entity_id;
                    }
                } catch (\Throwable) {
                    // Fail open if signals table isn't migrated yet.
                }
            }

            return [
                'following_ids' => $followingIds,
                'mutual_ids' => $mutualIds,
                'dm_partner_ids' => $dmPartnerIds,
                'followed_organizer_ids' => $followedOrgIds,
                'top_categories' => $categories,
                'top_hashtags' => $hashtags,
                'preferred_cities' => array_values(array_unique(array_filter($cities))),
                'friends_going_by_event' => $friendsGoing,
                'seen' => $seen,
                'skipped' => $skipped,
                'not_interested' => $notInterested,
            ];
        });
    }

    /**
     * @return array<int, true>
     */
    private function livePulseEventIds(): array
    {
        return Cache::remember('feed:live_pulse_events', 45, function () {
            try {
                $ids = PulseStream::where('status', PulseStream::STATUS_ACTIVE)
                    ->pluck('event_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->all();

                return array_fill_keys($ids, true);
            } catch (\Throwable) {
                return [];
            }
        });
    }

    /**
     * @param  string[]  $preferredCities
     */
    private function matchesPreferredCity(string $candidate, array $preferredCities): bool
    {
        foreach ($preferredCities as $city) {
            if ($city !== '' && (str_contains($candidate, $city) || str_contains($city, $candidate))) {
                return true;
            }
        }

        return false;
    }

    private function hasSignalsTable(): bool
    {
        if (self::$hasFeedSignalsTable === null) {
            try {
                self::$hasFeedSignalsTable = Schema::hasTable('feed_signals');
            } catch (\Throwable) {
                self::$hasFeedSignalsTable = false;
            }
        }

        return self::$hasFeedSignalsTable;
    }
}
