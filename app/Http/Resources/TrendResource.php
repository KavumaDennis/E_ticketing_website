<?php

namespace App\Http\Resources;

use App\Models\EventChallengeEntry;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\Trend;
use App\Models\TrendComment;
use App\Models\TrendLike;
use App\Models\TrendSave;
use App\Models\TrendShare;
use App\Models\User;
use App\Models\UserFollow;
use Illuminate\Support\Facades\Schema;

class TrendResource
{
    public static function comment(?TrendComment $comment, ?User $viewer = null): ?array
    {
        if (! $comment) {
            return null;
        }

        return [
            'id' => $comment->id,
            'trend_id' => $comment->trend_id,
            'parent_id' => $comment->parent_id ? (int) $comment->parent_id : null,
            'user' => UserResource::one($comment->relationLoaded('user') ? $comment->user : $comment->user()->first()),
            'comment' => $comment->comment,
            'likes_count' => (int) ($comment->getAttribute('likes_count') ?? $comment->likes()->count()),
            'is_liked' => (bool) ($viewer ? $comment->isLikedBy($viewer) : false),
            'replies_count' => (int) ($comment->getAttribute('replies_count') ?? $comment->replies()->count()),
            'created_at' => optional($comment->created_at)->toIso8601String(),
        ];
    }

    public static function comments(iterable $comments, ?User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($comment) => static::comment($comment, $viewer),
            iterator_to_array($comments)
        )));
    }

    /**
     * @param  array<string, mixed>|null  $ctx  Pre-batched lookup maps from many().
     */
    public static function one(?Trend $trend, ?User $viewer = null, ?array $ctx = null): ?array
    {
        if (! $trend) {
            return null;
        }

        if ($ctx === null) {
            $ctx = self::buildBatchContext([$trend], $viewer);
        }

        $tid = (int) $trend->id;
        $uid = $trend->user_id ? (int) $trend->user_id : null;
        $eid = $trend->event_id ? (int) $trend->event_id : null;

        $media = $trend->relationLoaded('media')
            ? $trend->media
            : $trend->media()->get();

        $mediaArray = array_values(array_map(function ($item) {
            return [
                'id' => $item->id,
                'url' => asset('storage/'.ltrim($item->path, '/')),
                'type' => $item->type,
                'order' => (int) $item->order,
            ];
        }, $media->all()));

        $event = $eid
            ? ($trend->relationLoaded('event') ? $trend->event : $trend->event()->first())
            : null;

        $challenge = $ctx['challenges'][$tid] ?? null;
        $verifiedAttendance = ($uid && $eid)
            ? isset($ctx['verified_attendance'][$uid.':'.$eid])
            : false;

        $ticketsDriven = ($uid && $eid)
            ? (int) ($ctx['tickets_driven'][$uid.':'.$eid] ?? 0)
            : 0;

        $creatorTotalDriven = $uid ? (int) ($ctx['creator_driven'][$uid] ?? 0) : 0;

        return [
            'id' => $tid,
            'user' => UserResource::one($trend->relationLoaded('user') ? $trend->user : $trend->user()->first()),
            'event' => $event ? [
                'id' => (int) $event->id,
                'event_name' => $event->event_name,
                'image' => $event->getFirstMediaUrlAttribute(),
            ] : null,
            'caption' => $trend->caption,
            'image' => $trend->getFirstMediaUrlAttribute(),
            'media' => $mediaArray,
            'location' => $trend->location,
            'interest_tags' => $trend->interest_tags ?: [],
            'hashtags' => $trend->relationLoaded('hashtags')
                ? $trend->hashtags->pluck('tag')->values()->all()
                : $trend->hashtags()->pluck('tag')->all(),
            'likes_count' => (int) ($trend->getAttribute('likes_count') ?? $trend->likes()->count()),
            'shares_count' => (int) ($trend->getAttribute('shares_count') ?? $trend->sharesCount()),
            'saves_count' => (int) ($trend->getAttribute('saves_count') ?? $trend->savesCount()),
            'comments_count' => (int) ($trend->getAttribute('comments_count') ?? $trend->comments()->count()),
            'is_liked' => isset($ctx['liked'][$tid]),
            'is_saved' => isset($ctx['saved'][$tid]),
            'is_shared' => isset($ctx['shared'][$tid]),
            'is_following_creator' => $uid ? isset($ctx['following_creators'][$uid]) : false,
            'is_sponsored' => (bool) $trend->is_sponsored,
            'is_boosted' => (bool) ((int) $trend->boost_level > 0),
            'is_editors_pick' => (bool) $trend->is_editors_pick,
            'verified_attendance' => $verifiedAttendance,
            'challenge_id' => $challenge ? (int) $challenge['id'] : null,
            'challenge' => $challenge,
            'tickets_driven_count' => $ticketsDriven,
            'creator_tastemaker' => self::tastemakerFromCount($creatorTotalDriven),
            'friends_going_count' => (int) ($trend->getAttribute('friends_going_count') ?? 0),
            'feed_reason' => $trend->getAttribute('feed_reason'),
            'created_at' => optional($trend->created_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $trends, ?User $viewer = null): array
    {
        $items = array_values(array_filter(iterator_to_array($trends)));
        if (empty($items)) {
            return [];
        }

        $ctx = self::buildBatchContext($items, $viewer);

        return array_values(array_filter(array_map(
            fn ($trend) => static::one($trend, $viewer, $ctx),
            $items
        )));
    }

    /**
     * Precompute viewer flags, verified attendance, active challenges, and promoter
     * attribution metrics for an entire page of trends in constant queries.
     *
     * @param  Trend[]  $trends
     * @return array<string, array<int|string, mixed>>
     */
    private static function buildBatchContext(array $trends, ?User $viewer): array
    {
        $trendIds = array_values(array_unique(array_map(fn (Trend $t) => (int) $t->id, $trends)));
        $creatorIds = array_values(array_unique(array_filter(array_map(fn (Trend $t) => $t->user_id ? (int) $t->user_id : null, $trends))));
        $eventIds = array_values(array_unique(array_filter(array_map(fn (Trend $t) => $t->event_id ? (int) $t->event_id : null, $trends))));

        $ctx = [
            'liked' => [],
            'saved' => [],
            'shared' => [],
            'following_creators' => [],
            'verified_attendance' => [],
            'challenges' => [],
            'tickets_driven' => [],
            'creator_driven' => [],
        ];

        if ($viewer && ! empty($trendIds)) {
            $ctx['liked'] = array_flip(
                TrendLike::where('user_id', $viewer->id)->whereIn('trend_id', $trendIds)->pluck('trend_id')->map(fn ($v) => (int) $v)->all()
            );
            $ctx['saved'] = array_flip(
                TrendSave::where('user_id', $viewer->id)->whereIn('trend_id', $trendIds)->pluck('trend_id')->map(fn ($v) => (int) $v)->all()
            );
            $ctx['shared'] = array_flip(
                TrendShare::where('user_id', $viewer->id)->whereIn('trend_id', $trendIds)->pluck('trend_id')->map(fn ($v) => (int) $v)->all()
            );
            if (! empty($creatorIds)) {
                $ctx['following_creators'] = array_flip(
                    UserFollow::where('follower_id', $viewer->id)->whereIn('following_id', $creatorIds)->pluck('following_id')->map(fn ($v) => (int) $v)->all()
                );
            }
        }

        // Batched verified attendance (door check-ins for creator + tagged event)
        if (! empty($creatorIds) && ! empty($eventIds)) {
            $checkIns = TicketCheckIn::whereIn('user_id', $creatorIds)
                ->whereIn('event_id', $eventIds)
                ->get(['user_id', 'event_id']);
            foreach ($checkIns as $ci) {
                $ctx['verified_attendance'][(int) $ci->user_id.':'.(int) $ci->event_id] = true;
            }
        }

        // Batched Hype Challenge entries linked to these trends
        if (! empty($trendIds) && Schema::hasTable('event_challenge_entries')) {
            $entries = EventChallengeEntry::whereIn('trend_id', $trendIds)
                ->with('challenge:id,event_id,title,hashtag,prize_summary')
                ->get();
            foreach ($entries as $entry) {
                if (! $entry->challenge) {
                    continue;
                }
                $ctx['challenges'][(int) $entry->trend_id] = [
                    'id' => (int) $entry->challenge->id,
                    'event_id' => (int) $entry->challenge->event_id,
                    'title' => $entry->challenge->title,
                    'hashtag' => $entry->challenge->hashtag,
                    'prize_summary' => $entry->challenge->prize_summary,
                ];
            }
        }

        // Batched tickets driven per (creator, event) and overall per creator
        if (! empty($creatorIds)) {
            $rows = TicketPurchase::whereIn('referred_by_user_id', $creatorIds)
                ->where('status', 'paid')
                ->where('base_total', '>', 0)
                ->selectRaw('referred_by_user_id, event_id, SUM(quantity) as total_qty')
                ->groupBy('referred_by_user_id', 'event_id')
                ->get();

            foreach ($rows as $row) {
                $uid = (int) $row->referred_by_user_id;
                $eid = (int) $row->event_id;
                $qty = (int) $row->total_qty;
                $ctx['tickets_driven'][$uid.':'.$eid] = $qty;
                $ctx['creator_driven'][$uid] = ($ctx['creator_driven'][$uid] ?? 0) + $qty;
            }
        }

        return $ctx;
    }

    private static function tastemakerFromCount(int $driven): ?array
    {
        if ($driven >= 50) {
            return ['tier' => 'city_legend', 'label' => 'City Legend', 'tickets_driven' => $driven];
        }
        if ($driven >= 20) {
            return ['tier' => 'crowd_starter', 'label' => 'Crowd Starter', 'tickets_driven' => $driven];
        }
        if ($driven >= 5) {
            return ['tier' => 'plug', 'label' => 'The Plug', 'tickets_driven' => $driven];
        }
        if ($driven >= 1) {
            return ['tier' => 'scout', 'label' => 'Vibe Scout', 'tickets_driven' => $driven];
        }

        return null;
    }

    public static function tree(iterable $comments, ?User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($comment) => tap(static::comment($comment, $viewer), function (&$node) use ($comment, $viewer) {
                if ($node) {
                    $node['replies'] = static::comments($comment->relationLoaded('replies') ? $comment->replies : [], $viewer);
                }
            }),
            iterator_to_array($comments)
        )));
    }
}
