<?php

namespace App\Http\Resources;

use App\Models\EventWishlistItem;
use App\Models\User;
use App\Models\WishlistGiftPool;
use App\Services\RewardEngine;

class WishlistItemResource
{
    public static function one(?EventWishlistItem $item, ?User $viewer = null): ?array
    {
        if (! $item) {
            return null;
        }

        $owner = $item->relationLoaded('user') ? $item->user : $item->user()->first();
        $event = $item->relationLoaded('event') ? $item->event : $item->event()->with(['organizer', 'media'])->first();
        $fulfilledBy = $item->fulfilled_by_user_id
            ? ($item->relationLoaded('fulfilledBy') ? $item->fulfilledBy : $item->fulfilledBy()->first())
            : null;
        $pool = $item->relationLoaded('pool') ? $item->pool : $item->pool()->with('contributions')->first();

        $isOwner = $viewer !== null && (int) $item->user_id === (int) $viewer->id;
        $tier = strtolower((string) ($item->preferred_ticket_type ?: 'regular'));
        $unitPrice = $event ? (int) ($event->{$tier.'_price'} ?? $event->regular_price ?? 0) : 0;

        $isUpcoming = $event ? $event->isUpcoming() : false;
        $isSoldOut = $event ? $event->isSoldOut() : false;
        $tierConfigured = $event ? $event->isTierConfigured($tier) : false;
        $tierRemaining = ($event && $tierConfigured) ? $event->remainingTicketsForTier($tier, true) : 0;
        $tierSoldOut = ! $tierConfigured || ($tierRemaining !== null && $tierRemaining <= 0);
        $isFulfilled = $item->isFulfilled();
        $canGift = ! $isOwner && ! $isFulfilled && $event !== null && $isUpcoming && ! $isSoldOut && ! $tierSoldOut;

        $rule = RewardEngine::rule('wishlist_gift_fulfilled');
        $bonusTokens = $rule
            ? (int) $rule->tokens
            : (int) config('rewards.rules.wishlist_gift_fulfilled.tokens', 300);

        $celebrationDate = $item->celebration_date ? $item->celebration_date->toDateString() : null;
        $daysUntilCelebration = null;
        if ($item->celebration_date) {
            $diff = (int) now()->startOfDay()->diffInDays($item->celebration_date->copy()->startOfDay(), false);
            if ($diff >= 0) {
                $daysUntilCelebration = $diff;
            }
        }

        return [
            'id' => (int) $item->id,
            'user_id' => (int) $item->user_id,
            'event_id' => (int) $item->event_id,
            'owner' => UserResource::public($owner),
            'event' => $event ? EventResource::one($event, $viewer, false) : null,
            'preferred_ticket_type' => $tier,
            'preferred_ticket_price' => $unitPrice,
            'desired_quantity' => (int) $item->desired_quantity,
            'fulfilled_quantity' => (int) $item->fulfilled_quantity,
            'remaining_quantity' => $item->remainingQuantity(),
            'note' => $item->note,
            'occasion_type' => $item->occasion_type,
            'celebration_date' => $celebrationDate,
            'days_until_celebration' => $daysUntilCelebration,
            'visibility' => (string) $item->visibility,
            'status' => $isFulfilled ? EventWishlistItem::STATUS_FULFILLED : EventWishlistItem::STATUS_ACTIVE,
            'is_fulfilled' => $isFulfilled,
            'fulfilled_at' => optional($item->fulfilled_at)->toIso8601String(),
            'fulfilled_by' => $fulfilledBy ? UserResource::public($fulfilledBy) : null,
            'is_owner' => $isOwner,
            'can_gift' => $canGift,
            'gift_bonus_tokens' => $unitPrice > 0 ? $bonusTokens : 0,
            'active_pool' => self::poolSummary($pool),
            'created_at' => optional($item->created_at)->toIso8601String(),
        ];
    }

    public static function poolSummary(?WishlistGiftPool $pool): ?array
    {
        if (! $pool) {
            return null;
        }

        $completedContributions = $pool->relationLoaded('contributions')
            ? $pool->contributions->where('status', 'completed')
            : $pool->contributions()->where('status', 'completed')->get();

        $pct = $pool->target_amount > 0
            ? min(100, (int) round(($pool->raised_amount / $pool->target_amount) * 100))
            : 0;

        return [
            'id' => (int) $pool->id,
            'uuid' => $pool->uuid,
            'share_url' => $pool->uuid ? url('/w/'.$pool->uuid) : null,
            'ticket_tier' => (string) $pool->ticket_tier,
            'desired_quantity' => max(1, (int) ($pool->desired_quantity ?: 1)),
            'target_amount' => (float) $pool->target_amount,
            'raised_amount' => (float) $pool->raised_amount,
            'remaining_amount' => max(0.0, round((float) $pool->target_amount - (float) $pool->raised_amount, 2)),
            'progress_percent' => $pct,
            'currency' => (string) $pool->currency,
            'occasion_label' => $pool->occasion_label,
            'occasion_type' => $pool->occasion_type,
            'status' => (string) $pool->status,
            'contributors_count' => $completedContributions->map(
                fn ($c) => $c->contributor_user_id ? 'u:'.$c->contributor_user_id : 'g:'.$c->id
            )->unique()->count(),
            'fallback_credit_tokens' => (int) ($pool->fallback_credit_tokens ?? 0),
        ];
    }

    public static function many(iterable $items, ?User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($item) => static::one($item, $viewer),
            iterator_to_array($items)
        )));
    }
}
