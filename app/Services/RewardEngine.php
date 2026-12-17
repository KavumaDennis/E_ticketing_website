<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Event;
use App\Models\EventCommunity;
use App\Models\EventRecommendation;
use App\Models\EventWishlistItem;
use App\Models\Message;
use App\Models\Organizer;
use App\Models\OrganizerAward;
use App\Models\Postcard;
use App\Models\RewardAward;
use App\Models\RewardRule;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\Trend;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Rule-driven earning. The numbers always come from reward_rules (seeded from
 * config, editable in the database); this class only decides whether a rule has
 * fired and then records the award once.
 *
 * Duplicate protection has two layers:
 *  - reward_awards.idempotency_key is unique, so the same qualifying activity
 *    cannot pay twice even when observers and webhooks both run;
 *  - per-user caps, cooldowns and daily limits are evaluated against that table.
 */
class RewardEngine
{
    /** The active rule, or the config fallback when the catalogue has not been seeded. */
    public static function rule(string $key): ?RewardRule
    {
        $stored = RewardRule::where('key', $key)->first();

        if ($stored !== null) {
            return $stored->is_active ? $stored : null;
        }

        $config = config('rewards.rules.'.$key);

        if (! is_array($config)) {
            return null;
        }

        return new RewardRule(array_merge($config, ['key' => $key, 'is_active' => true]));
    }

    /**
     * Record and pay one award for a qualifying activity.
     *
     * $subjectKey must identify the activity (an event, a community, a postcard).
     * Returns null when the activity was already rewarded or a cap blocked it.
     */
    public static function award(
        string $ruleKey,
        User $user,
        string $subjectKey,
        ?Model $subject = null,
        array $metadata = [],
        ?CarbonInterface $at = null
    ): ?RewardAward {
        if (! config('rewards.enabled', true)) {
            return null;
        }

        $rule = static::rule($ruleKey);

        if ($rule === null) {
            return null;
        }

        $idempotencyKey = substr($ruleKey.':'.$user->id.':'.$subjectKey, 0, 120);

        if (RewardAward::where('idempotency_key', $idempotencyKey)->exists()) {
            return null;
        }

        $history = RewardAward::where('user_id', $user->id)->where('rule_key', $ruleKey);

        if (! $rule->is_repeatable && (clone $history)->exists()) {
            return null;
        }

        if ($rule->max_per_user !== null && (clone $history)->count() >= (int) $rule->max_per_user) {
            return null;
        }

        if ($rule->daily_cap !== null
            && (clone $history)->where('created_at', '>=', now()->startOfDay())->count() >= (int) $rule->daily_cap) {
            return null;
        }

        if ($rule->cooldown_hours !== null) {
            $last = (clone $history)->latest('created_at')->value('created_at');

            if ($last !== null && Carbon::parse($last)->addHours((int) $rule->cooldown_hours)->isFuture()) {
                return null;
            }
        }

        try {
            return DB::transaction(function () use ($rule, $ruleKey, $user, $subject, $idempotencyKey, $metadata, $at) {
                $award = RewardAward::create([
                    'user_id' => $user->id,
                    'rule_key' => $ruleKey,
                    'subject_type' => $subject ? get_class($subject) : null,
                    'subject_id' => $subject?->getKey(),
                    'tokens' => (int) $rule->tokens,
                    'reputation' => (int) $rule->reputation,
                    'idempotency_key' => $idempotencyKey,
                    'metadata' => $metadata ?: null,
                ]);

                if ((int) $rule->tokens > 0) {
                    RewardService::earn(
                        $user,
                        (int) $rule->tokens,
                        $rule->name,
                        $subject ? get_class($subject) : null,
                        $subject?->getKey(),
                        'award:'.$idempotencyKey,
                        ['rule_key' => $ruleKey] + $metadata
                    );
                }

                if ((int) $rule->reputation > 0) {
                    RewardService::recordReputation(
                        $user,
                        'rule:'.$ruleKey,
                        (int) $rule->reputation,
                        $subject ? get_class($subject) : null,
                        $subject?->getKey(),
                        null,
                        ['rule_key' => $ruleKey] + $metadata
                    );
                }

                if ($at !== null) {
                    $award->created_at = $at;
                    $award->saveQuietly();
                }

                return $award;
            });
        } catch (QueryException $e) {
            // A concurrent caller already paid for this exact activity.
            $existing = RewardAward::where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                return null;
            }

            throw $e;
        }
    }

    /* =======================================================================
     |  Event attendance (only ever a verified door check-in)
     * ====================================================================== */

    public static function evaluateAttendance(User $user, TicketCheckIn $checkIn): void
    {
        if (! config('rewards.enabled', true)) {
            return;
        }

        $event = $checkIn->relationLoaded('event') ? $checkIn->event : $checkIn->event()->first();

        if ($event === null) {
            return;
        }

        $at = $checkIn->checked_in_at ?? now();

        $count = TicketCheckIn::where('user_id', $user->id)
            ->distinct()
            ->count('event_id');

        static::award('attendance_first', $user, 'event:'.$event->id, $event, ['event_id' => (int) $event->id], $at);
        static::award('attendance_repeat', $user, 'checkin:'.$checkIn->id, $event, ['event_id' => (int) $event->id], $at);

        $category = strtolower(trim((string) $event->category));

        if ($category !== '') {
            $attendedEventIds = TicketCheckIn::where('user_id', $user->id)->select('event_id');
            $seenBefore = Event::whereIn('id', $attendedEventIds)
                ->whereKeyNot($event->id)
                ->whereRaw('LOWER(category) = ?', [$category])
                ->exists();

            if (! $seenBefore) {
                static::award('attendance_explorer', $user, 'category:'.$category, $event, ['category' => $category], $at);
            }
        }

        foreach ([5, 10] as $milestone) {
            if ($count >= $milestone) {
                static::award('attendance_milestone_'.$milestone, $user, 'count:'.$milestone, $event, ['count' => $milestone], $at);
            }
        }

        AchievementService::evaluate($user);
    }

    /* =======================================================================
     |  Communities
     * ====================================================================== */

    public static function evaluateCommunityJoin(User $user, EventCommunity $community): void
    {
        static::award('community_join', $user, 'community:'.$community->id, $community, ['event_id' => (int) $community->event_id]);

        AchievementService::evaluate($user);
    }

    public static function evaluateCommunityMessage(User $user, Conversation $conversation): void
    {
        if ($conversation->event_id === null) {
            return;
        }

        $messages = Message::where('conversation_id', $conversation->id)
            ->where('sender_id', $user->id);

        $count = (clone $messages)->count();

        if ($count < 10) {
            return;
        }

        $days = (clone $messages)
            ->selectRaw('DATE(created_at) as activity_day')
            ->distinct()
            ->pluck('activity_day')
            ->count();

        foreach ([10, 50] as $threshold) {
            $rule = static::rule('community_contribution_'.$threshold);

            if ($rule === null) {
                continue;
            }

            if ($count < $threshold) {
                continue;
            }

            $requiredDays = (int) $rule->param('distinct_days', 0);

            if ($days < $requiredDays) {
                continue;
            }

            static::award(
                'community_contribution_'.$threshold,
                $user,
                'community:'.$conversation->id,
                $conversation,
                ['message_count' => $count, 'distinct_days' => $days]
            );
        }

        AchievementService::evaluate($user);
    }

    /* =======================================================================
     |  Content and recommendations
     * ====================================================================== */

    public static function evaluatePostcard(User $user, Postcard $postcard): void
    {
        static::award('content_postcard', $user, 'postcard:'.$postcard->id, $postcard);

        if ($postcard->event_id !== null) {
            static::award('content_event', $user, 'postcard:'.$postcard->id, $postcard, ['event_id' => (int) $postcard->event_id]);
        }

        AchievementService::evaluate($user);
    }

    /** Trends linked to an event are event content too; the rest only feed badges. */
    public static function evaluateTrend(User $user, Trend $trend): void
    {
        if ($trend->event_id !== null) {
            static::award('content_event', $user, 'trend:'.$trend->id, $trend, ['event_id' => (int) $trend->event_id]);
        }

        AchievementService::evaluate($user);
    }

    public static function evaluateRecommendation(User $user, EventRecommendation $recommendation): void
    {
        static::award(
            'recommendation_share',
            $user,
            'recommendation:'.$recommendation->id,
            $recommendation,
            ['event_id' => (int) $recommendation->event_id]
        );

        if ($recommendation->converted_at !== null) {
            static::award(
                'recommendation_converted',
                $user,
                'recommendation:'.$recommendation->id,
                $recommendation,
                ['event_id' => (int) $recommendation->event_id]
            );
        }

        AchievementService::evaluate($user);
    }

    /* =======================================================================
     |  Wish List Gifting — bonus tokens for surprising a friend
     * ====================================================================== */

    /**
     * Awards bonus reward tokens and reputation when a user buys a paid ticket
     * that fulfills a friend's event wish list item. Anti-abuse protections:
     *  - Never rewards self-gifts.
     *  - Requires a paid ticket (base_total > 0) so free events cannot be farmed.
     *  - Idempotent per (gifter, purchase) with daily_cap enforced by award().
     */
    public static function evaluateWishlistGift(
        User $gifter,
        TicketPurchase $purchase,
        ?EventWishlistItem $wishlistItem
    ): int {
        if (! config('rewards.enabled', true)) {
            return 0;
        }

        if ($wishlistItem === null || (int) $gifter->id === (int) $purchase->user_id) {
            return 0;
        }

        if ((float) ($purchase->base_total ?? 0) <= 0) {
            return 0;
        }

        $award = static::award(
            'wishlist_gift_fulfilled',
            $gifter,
            'purchase:'.$purchase->id,
            $purchase,
            [
                'event_id' => (int) $purchase->event_id,
                'recipient_id' => (int) $purchase->user_id,
                'wishlist_item_id' => (int) $wishlistItem->id,
            ]
        );

        AchievementService::evaluate($gifter);

        return $award ? (int) $award->tokens : 0;
    }

    /** Organiser recognition is a deliberate human award, recorded separately from automatic rules. */
    public static function awardOrganizerRecognition(
        Organizer $organizer,
        ?Event $event,
        User $recipient,
        User $awardedBy,
        string $title,
        ?string $note = null,
        ?string $achievementKey = null,
        ?int $tokens = null,
        ?int $reputation = null
    ): OrganizerAward {
        $award = OrganizerAward::create([
            'organizer_id' => $organizer->id,
            'event_id' => $event?->id,
            'user_id' => $recipient->id,
            'awarded_by' => $awardedBy->id,
            'title' => $title,
            'note' => $note,
            'achievement_key' => $achievementKey,
            'tokens' => max(0, (int) ($tokens ?? 0)),
            'reputation' => max(0, (int) ($reputation ?? 0)),
        ]);

        if ($award->tokens > 0) {
            RewardService::earn(
                $recipient,
                $award->tokens,
                'Organiser recognition: '.$title,
                OrganizerAward::class,
                $award->id,
                'organizer-award:'.$award->id,
                ['organizer_id' => (int) $organizer->id, 'event_id' => $event?->id]
            );
        }

        if ($award->reputation > 0) {
            RewardService::recordReputation(
                $recipient,
                'organizer_recognition',
                $award->reputation,
                OrganizerAward::class,
                $award->id,
                $awardedBy->id,
                ['organizer_id' => (int) $organizer->id, 'event_id' => $event?->id]
            );
        }

        if ($achievementKey !== null) {
            AchievementService::unlockByKey($recipient, $achievementKey);
        } else {
            AchievementService::evaluate($recipient);
        }

        Log::info('Organiser recognition awarded', [
            'organizer_id' => $organizer->id,
            'user_id' => $recipient->id,
            'award_id' => $award->id,
        ]);

        return $award;
    }
}
