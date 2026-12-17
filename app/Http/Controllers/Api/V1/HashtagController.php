<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\PostcardResource;
use App\Http\Resources\TrendResource;
use App\Models\Event;
use App\Models\EventHypeChallenge;
use App\Models\Hashtag;
use App\Models\Postcard;
use App\Models\Trend;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class HashtagController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => 'nullable|string|max:100',
            'following' => 'nullable|boolean',
        ]);

        $viewer = $request->user();
        $hasFollowsTable = Schema::hasTable('hashtag_follows');
        $cutoff = now()->subHours(72);

        $withCounts = [
            'trends',
            'trends as recent_trends_count' => fn ($q) => $q->where('trends.created_at', '>=', $cutoff),
            'postcards as active_postcards_count' => fn ($q) => $q->active()->where('privacy', 'public'),
        ];

        if ($hasFollowsTable) {
            $withCounts[] = 'followers';
        }

        $query = Hashtag::query()->withCount($withCounts);

        $needle = ! empty($validated['q'])
            ? mb_strtolower(ltrim(trim($validated['q']), '#'))
            : '';

        if ($needle !== '') {
            // Substring match so "music" finds both #music and #livemusic
            $query->where('tag', 'like', '%'.$needle.'%');
        }

        if ($request->boolean('following') && $viewer && $hasFollowsTable) {
            $query->whereHas('followers', fn ($q) => $q->where('users.id', $viewer->id));
        }

        $candidates = $query->limit(120)->get();

        // Filter out dead tags (0 trends & 0 active public postcards) when browsing trending
        $followedIds = ($viewer && $hasFollowsTable)
            ? DB::table('hashtag_follows')
                ->where('user_id', $viewer->id)
                ->pluck('hashtag_id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];
        $followedSet = array_flip($followedIds);

        $filtered = $candidates->filter(function (Hashtag $tag) use ($needle, $followedSet) {
            $liveTotal = (int) ($tag->trends_count ?? 0) + (int) ($tag->active_postcards_count ?? 0);
            if ($needle !== '') {
                return true;
            }

            return $liveTotal > 0 || isset($followedSet[$tag->id]);
        });

        // Rank: for search, prioritize exact > prefix > substring, then live usage;
        // for discovery, rank by trending velocity (recent 72h activity + active postcards + total trends).
        $sorted = $filtered->sort(function (Hashtag $a, Hashtag $b) use ($needle) {
            if ($needle !== '') {
                $aRank = $a->tag === $needle ? 0 : (str_starts_with($a->tag, $needle) ? 1 : 2);
                $bRank = $b->tag === $needle ? 0 : (str_starts_with($b->tag, $needle) ? 1 : 2);
                if ($aRank !== $bRank) {
                    return $aRank <=> $bRank;
                }
            }

            $aVelocity = ((int) ($a->recent_trends_count ?? 0) * 3)
                + ((int) ($a->active_postcards_count ?? 0) * 2)
                + (int) ($a->trends_count ?? 0);
            $bVelocity = ((int) ($b->recent_trends_count ?? 0) * 3)
                + ((int) ($b->active_postcards_count ?? 0) * 2)
                + (int) ($b->trends_count ?? 0);

            if ($aVelocity !== $bVelocity) {
                return $bVelocity <=> $aVelocity;
            }

            return strcmp($a->tag, $b->tag);
        })->take(40)->values();

        // Batch-resolve top_event & cover_image for all returned tags in minimal queries (no client N+1)
        $tagIds = $sorted->pluck('id')->all();
        [$topEventsByTag, $coverImagesByTag] = $this->resolveDiscoveryCovers($tagIds);

        $hashtagsPayload = $sorted->map(function (Hashtag $tag, int $index) use ($followedSet, $topEventsByTag, $coverImagesByTag) {
            $trendsCount = (int) ($tag->trends_count ?? 0);
            $postsCount = (int) ($tag->active_postcards_count ?? 0);
            $liveTotal = $trendsCount + $postsCount;
            $topEvent = $topEventsByTag[$tag->id] ?? null;
            $coverImage = $topEvent['image'] ?? ($coverImagesByTag[$tag->id] ?? null);

            return [
                'id' => (int) $tag->id,
                'tag' => $tag->tag,
                'rank' => $index + 1,
                'usages_count' => $liveTotal,
                'trends_count' => $trendsCount,
                'posts_count' => $postsCount,
                'recent_count' => (int) ($tag->recent_trends_count ?? 0) + $postsCount,
                'followers_count' => (int) ($tag->followers_count ?? 0),
                'is_following' => isset($followedSet[$tag->id]),
                'cover_image' => $coverImage,
                'top_event' => $topEvent,
            ];
        })->values();

        // Also include the viewer's followed tags summary on empty discovery queries
        $followedPayload = [];
        if ($needle === '' && $viewer && $hasFollowsTable && ! empty($followedIds)) {
            $followedPayload = Hashtag::query()
                ->whereIn('id', $followedIds)
                ->withCount([
                    'trends',
                    'postcards as active_postcards_count' => fn ($q) => $q->active()->where('privacy', 'public'),
                ])
                ->orderBy('tag')
                ->get()
                ->map(fn (Hashtag $t) => [
                    'id' => (int) $t->id,
                    'tag' => $t->tag,
                    'usages_count' => (int) ($t->trends_count ?? 0) + (int) ($t->active_postcards_count ?? 0),
                    'is_following' => true,
                ])
                ->values()
                ->all();
        }

        return $this->ok('Hashtags retrieved successfully.', [
            'hashtags' => $hashtagsPayload,
            'followed_hashtags' => $followedPayload,
        ]);
    }

    public function feed(Request $request, string $tag): JsonResponse
    {
        $viewer = $request->user();
        $normalized = Hashtag::normalize($tag) ?? mb_strtolower(ltrim(trim($tag), '#'));
        $perPage = max(1, min(50, (int) ($request->integer('per_page', 18) ?: 18)));
        $sort = $request->input('sort', 'recent') === 'top' ? 'top' : 'recent';
        $filter = in_array($request->input('filter'), ['all', 'trends', 'posts'], true)
            ? $request->input('filter')
            : 'all';

        $hashtag = Hashtag::where('tag', $normalized)->first();
        $hasFollowsTable = Schema::hasTable('hashtag_follows');

        $challenges = $this->resolveChallengesForTag($normalized);

        if (! $hashtag) {
            return $this->ok('Hashtag feed retrieved successfully.', [
                'posts' => [],
                'trends' => [],
                'tag' => $normalized,
                'usages_count' => 0,
                'followers_count' => 0,
                'is_following' => false,
                'linked_events' => [],
                'challenges' => $challenges,
                'related_tags' => [],
            ]);
        }

        $trendsQuery = $hashtag->trends()
            ->with(['user', 'event', 'media', 'hashtags'])
            ->withCount(['likes', 'shares', 'comments']);

        if ($sort === 'top') {
            $trendsQuery->orderByRaw('(likes_count + shares_count * 2 + comments_count) DESC')
                ->latest('trends.created_at');
        } else {
            $trendsQuery->latest('trends.created_at');
        }

        $postsQuery = $hashtag->postcards()
            ->with(['user', 'media', 'hashtags', 'event', 'place'])
            ->active()
            ->visibleTo($viewer)
            ->withCount(['likes', 'comments']);

        if ($sort === 'top') {
            $postsQuery->orderByRaw('(likes_count + comments_count) DESC')
                ->latest('postcards.created_at');
        } else {
            $postsQuery->latest('postcards.created_at');
        }

        $trends = $filter === 'posts'
            ? $trendsQuery->whereRaw('1 = 0')->paginate($perPage)
            : $trendsQuery->paginate($perPage);

        $posts = $filter === 'trends'
            ? $postsQuery->whereRaw('1 = 0')->paginate($perPage)
            : $postsQuery->paginate($perPage);

        $paginator = $trends->total() >= $posts->total() ? $trends : $posts;

        $followersCount = $hasFollowsTable ? (int) $hashtag->followers()->count() : 0;
        $isFollowing = ($viewer && $hasFollowsTable)
            ? $hashtag->followers()->where('users.id', $viewer->id)->exists()
            : false;

        $page = (int) $request->integer('page', 1);
        $linkedEvents = $page <= 1 ? $this->resolveLinkedEvents($hashtag) : [];
        $relatedTags = $page <= 1 ? $this->resolveRelatedTags($hashtag) : [];

        return $this->paged($paginator, 'Hashtag feed retrieved successfully.', [
            'trends' => TrendResource::many($trends->items(), $viewer),
            'posts' => PostcardResource::many($posts->items(), $viewer),
            'tag' => $normalized,
            'usages_count' => (int) ($trends->total() + $posts->total()),
            'followers_count' => $followersCount,
            'is_following' => $isFollowing,
            'linked_events' => $linkedEvents,
            'challenges' => $page <= 1 ? $challenges : [],
            'related_tags' => $relatedTags,
        ]);
    }

    /**
     * POST /api/v1/hashtags/{tag}/follow
     */
    public function follow(Request $request, string $tag): JsonResponse
    {
        $normalized = Hashtag::normalize($tag);
        if (! $normalized) {
            return $this->fail('Invalid hashtag (must be 2-50 letters, numbers, or underscores).', [], 422);
        }

        $hashtag = Hashtag::firstOrCreate(['tag' => $normalized]);
        $hashtag->followers()->syncWithoutDetaching([$request->user()->id]);

        return $this->ok('Hashtag followed.', [
            'tag' => $hashtag->tag,
            'is_following' => true,
            'followers_count' => (int) $hashtag->followers()->count(),
        ]);
    }

    /**
     * DELETE /api/v1/hashtags/{tag}/follow
     */
    public function unfollow(Request $request, string $tag): JsonResponse
    {
        $normalized = Hashtag::normalize($tag) ?? mb_strtolower(ltrim(trim($tag), '#'));
        $hashtag = Hashtag::where('tag', $normalized)->first();

        if ($hashtag) {
            $hashtag->followers()->detach($request->user()->id);
        }

        return $this->ok('Hashtag unfollowed.', [
            'tag' => $normalized,
            'is_following' => false,
            'followers_count' => $hashtag ? (int) $hashtag->followers()->count() : 0,
        ]);
    }

    /**
     * Resolve top_event and fallback media cover_image for a batch of hashtag IDs
     * without N+1 queries.
     *
     * @param  int[]  $tagIds
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, string>}
     */
    private function resolveDiscoveryCovers(array $tagIds): array
    {
        if (empty($tagIds)) {
            return [[], []];
        }

        // 1. Find the most-linked event per hashtag across trends + active public postcards
        $trendEventRows = DB::table('hashtag_trend')
            ->join('trends', 'trends.id', '=', 'hashtag_trend.trend_id')
            ->whereIn('hashtag_trend.hashtag_id', $tagIds)
            ->whereNotNull('trends.event_id')
            ->select('hashtag_trend.hashtag_id', 'trends.event_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('hashtag_trend.hashtag_id', 'trends.event_id')
            ->get();

        $postcardEventRows = DB::table('hashtag_postcard')
            ->join('postcards', 'postcards.id', '=', 'hashtag_postcard.postcard_id')
            ->whereIn('hashtag_postcard.hashtag_id', $tagIds)
            ->whereNotNull('postcards.event_id')
            ->where('postcards.privacy', 'public')
            ->where(function ($q) {
                $q->whereNull('postcards.expires_at')->orWhere('postcards.expires_at', '>', now());
            })
            ->select('hashtag_postcard.hashtag_id', 'postcards.event_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('hashtag_postcard.hashtag_id', 'postcards.event_id')
            ->get();

        $eventCountsByTag = [];
        foreach ($trendEventRows as $row) {
            $tid = (int) $row->hashtag_id;
            $eid = (int) $row->event_id;
            $eventCountsByTag[$tid][$eid] = ($eventCountsByTag[$tid][$eid] ?? 0) + (int) $row->cnt;
        }
        foreach ($postcardEventRows as $row) {
            $tid = (int) $row->hashtag_id;
            $eid = (int) $row->event_id;
            $eventCountsByTag[$tid][$eid] = ($eventCountsByTag[$tid][$eid] ?? 0) + (int) $row->cnt;
        }

        $bestEventIdByTag = [];
        foreach ($eventCountsByTag as $tid => $counts) {
            arsort($counts);
            $bestEventIdByTag[$tid] = (int) array_key_first($counts);
        }

        $events = ! empty($bestEventIdByTag)
            ? Event::with('media')->whereIn('id', array_values(array_unique($bestEventIdByTag)))->get()->keyBy('id')
            : collect();

        $topEventsByTag = [];
        foreach ($bestEventIdByTag as $tid => $eid) {
            $ev = $events->get($eid);
            if (! $ev) {
                continue;
            }
            $topEventsByTag[$tid] = [
                'id' => (int) $ev->id,
                'event_name' => $ev->event_name,
                'image' => $ev->getFirstMediaUrlAttribute(),
            ];
        }

        // 2. For tags without an event image, fall back to the latest trend image/media
        $missingCoverIds = array_values(array_filter($tagIds, fn ($id) => empty($topEventsByTag[$id]['image'])));
        $coverImagesByTag = [];

        if (! empty($missingCoverIds)) {
            $latestTrendMedia = DB::table('hashtag_trend')
                ->join('trends', 'trends.id', '=', 'hashtag_trend.trend_id')
                ->leftJoin('trend_media', function ($join) {
                    $join->on('trend_media.trend_id', '=', 'trends.id')
                        ->where('trend_media.type', '=', 'image');
                })
                ->whereIn('hashtag_trend.hashtag_id', $missingCoverIds)
                ->orderByDesc('trends.created_at')
                ->select('hashtag_trend.hashtag_id', 'trend_media.path as media_path', 'trends.image as legacy_image')
                ->get();

            foreach ($latestTrendMedia as $row) {
                $tid = (int) $row->hashtag_id;
                if (isset($coverImagesByTag[$tid])) {
                    continue;
                }
                $path = $row->media_path ?: $row->legacy_image;
                if ($path) {
                    $coverImagesByTag[$tid] = asset('storage/'.ltrim((string) $path, '/'));
                }
            }
        }

        return [$topEventsByTag, $coverImagesByTag];
    }

    /**
     * Resolve top linked events for a hashtag topic page.
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolveLinkedEvents(Hashtag $hashtag): array
    {
        $counts = [];

        $trendEvents = DB::table('hashtag_trend')
            ->join('trends', 'trends.id', '=', 'hashtag_trend.trend_id')
            ->where('hashtag_trend.hashtag_id', $hashtag->id)
            ->whereNotNull('trends.event_id')
            ->select('trends.event_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('trends.event_id')
            ->get();

        foreach ($trendEvents as $row) {
            $counts[(int) $row->event_id] = ($counts[(int) $row->event_id] ?? 0) + (int) $row->cnt;
        }

        $postcardEvents = DB::table('hashtag_postcard')
            ->join('postcards', 'postcards.id', '=', 'hashtag_postcard.postcard_id')
            ->where('hashtag_postcard.hashtag_id', $hashtag->id)
            ->whereNotNull('postcards.event_id')
            ->where('postcards.privacy', 'public')
            ->where(function ($q) {
                $q->whereNull('postcards.expires_at')->orWhere('postcards.expires_at', '>', now());
            })
            ->select('postcards.event_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('postcards.event_id')
            ->get();

        foreach ($postcardEvents as $row) {
            $counts[(int) $row->event_id] = ($counts[(int) $row->event_id] ?? 0) + (int) $row->cnt;
        }

        if (empty($counts)) {
            return [];
        }

        arsort($counts);
        $topIds = array_slice(array_keys($counts), 0, 8);
        $events = Event::with('media')->whereIn('id', $topIds)->get()->keyBy('id');

        $result = [];
        foreach ($topIds as $eid) {
            $ev = $events->get($eid);
            if (! $ev) {
                continue;
            }
            $result[] = [
                'id' => (int) $ev->id,
                'event_name' => $ev->event_name,
                'image' => $ev->getFirstMediaUrlAttribute(),
                'event_date' => optional($ev->event_date)->toDateString(),
                'venue' => $ev->venue,
                'location' => $ev->location,
                'category' => $ev->category,
                'tagged_count' => (int) $counts[$eid],
            ];
        }

        return $result;
    }

    /**
     * Resolve active Hype Challenges using this hashtag.
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolveChallengesForTag(string $normalizedTag): array
    {
        if ($normalizedTag === '' || ! Schema::hasTable('event_hype_challenges')) {
            return [];
        }

        return EventHypeChallenge::query()
            ->with('event:id,event_name')
            ->withCount('entries')
            ->where('status', EventHypeChallenge::STATUS_ACTIVE)
            ->whereNotNull('hashtag')
            ->whereRaw('LOWER(TRIM(LEADING "#" FROM TRIM(hashtag))) = ?', [$normalizedTag])
            ->latest('id')
            ->limit(6)
            ->get()
            ->map(fn (EventHypeChallenge $c) => [
                'id' => (int) $c->id,
                'event_id' => (int) $c->event_id,
                'event_name' => $c->event?->event_name,
                'title' => $c->title,
                'hashtag' => Hashtag::normalize($c->hashtag) ?? $normalizedTag,
                'prize_summary' => $c->prize_summary,
                'entries_count' => (int) ($c->entries_count ?? 0),
            ])
            ->values()
            ->all();
    }

    /**
     * Resolve co-occurring hashtags from trends & active postcards in this topic.
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolveRelatedTags(Hashtag $hashtag): array
    {
        $trendIds = DB::table('hashtag_trend')
            ->where('hashtag_id', $hashtag->id)
            ->pluck('trend_id')
            ->all();

        $coCounts = [];
        if (! empty($trendIds)) {
            $rows = DB::table('hashtag_trend')
                ->whereIn('trend_id', $trendIds)
                ->where('hashtag_id', '!=', $hashtag->id)
                ->select('hashtag_id', DB::raw('COUNT(*) as cnt'))
                ->groupBy('hashtag_id')
                ->orderByDesc('cnt')
                ->limit(12)
                ->get();

            foreach ($rows as $row) {
                $coCounts[(int) $row->hashtag_id] = ($coCounts[(int) $row->hashtag_id] ?? 0) + (int) $row->cnt;
            }
        }

        $postcardIds = DB::table('hashtag_postcard')
            ->join('postcards', 'postcards.id', '=', 'hashtag_postcard.postcard_id')
            ->where('hashtag_postcard.hashtag_id', $hashtag->id)
            ->where('postcards.privacy', 'public')
            ->where(function ($q) {
                $q->whereNull('postcards.expires_at')->orWhere('postcards.expires_at', '>', now());
            })
            ->pluck('hashtag_postcard.postcard_id')
            ->all();

        if (! empty($postcardIds)) {
            $rows = DB::table('hashtag_postcard')
                ->whereIn('postcard_id', $postcardIds)
                ->where('hashtag_id', '!=', $hashtag->id)
                ->select('hashtag_id', DB::raw('COUNT(*) as cnt'))
                ->groupBy('hashtag_id')
                ->orderByDesc('cnt')
                ->limit(12)
                ->get();

            foreach ($rows as $row) {
                $coCounts[(int) $row->hashtag_id] = ($coCounts[(int) $row->hashtag_id] ?? 0) + (int) $row->cnt;
            }
        }

        if (empty($coCounts)) {
            return [];
        }

        arsort($coCounts);
        $topIds = array_slice(array_keys($coCounts), 0, 8);
        $tags = Hashtag::whereIn('id', $topIds)->get()->keyBy('id');

        $result = [];
        foreach ($topIds as $id) {
            $t = $tags->get($id);
            if (! $t) {
                continue;
            }
            $result[] = [
                'id' => (int) $t->id,
                'tag' => $t->tag,
                'co_count' => (int) $coCounts[$id],
            ];
        }

        return $result;
    }
}
