<?php

namespace App\Services\Marketing;

use App\Models\CreatorAttribution;
use App\Models\Event;
use App\Models\EventMarketingCampaign;
use App\Models\Notification;
use App\Models\PromoterMilestoneClaim;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Services\PaymentFulfillmentService;
use App\Services\RewardService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Universal Fan-to-Fan Attribution & Bounty Engine.
 *
 * Every user on Akavaako can promote any participating event via Trends,
 * Postcards, PULSE streams/moments, Squads, or direct share links.
 */
class AttributionService
{
    public function __construct(
        private readonly PromoterWalletService $wallet
    ) {
    }

    /**
     * Get or initialize the event's marketing campaign with platform defaults.
     * Because Akavaako is an open fan-marketing ecosystem, every event has an
     * active default campaign unless the organizer explicitly disables it.
     */
    public function campaignFor(Event $event): EventMarketingCampaign
    {
        $existing = $event->relationLoaded('marketingCampaign')
            ? $event->marketingCampaign
            : $event->marketingCampaign()->first();

        if ($existing) {
            return $existing;
        }

        $defaults = config('marketing.campaign_defaults', []);

        return EventMarketingCampaign::firstOrCreate(
            ['event_id' => $event->id],
            [
                'is_enabled' => (bool) ($defaults['is_enabled'] ?? true),
                'squads_enabled' => (bool) ($defaults['squads_enabled'] ?? true),
                'commission_percent' => (float) ($defaults['commission_percent'] ?? 5.0),
                'commission_fixed_ugx' => $defaults['commission_fixed_ugx'] ?? null,
                'token_bonus_per_sale' => (int) ($defaults['token_bonus_per_sale'] ?? 250),
                'milestone_sales_target' => $defaults['milestone_sales_target'] ?? 5,
                'milestone_reward_type' => (string) ($defaults['milestone_reward_type'] ?? EventMarketingCampaign::REWARD_FREE_REGULAR),
                'clearing_policy' => (string) ($defaults['clearing_policy'] ?? EventMarketingCampaign::CLEARING_AFTER_24H),
                'squad_perk_tokens' => (int) ($defaults['squad_perk_tokens'] ?? 1500),
                'squad_min_size' => (int) ($defaults['squad_min_size'] ?? 3),
                'squad_organizer_perk_label' => $defaults['squad_organizer_perk_label'] ?? null,
            ]
        );
    }

    /**
     * Record a click/tap from a Trend, Postcard, PULSE stream/moment, Squad, or external link.
     */
    public function recordTouch(
        Event $event,
        User $promoter,
        string $sourceType = 'link',
        ?int $sourceId = null,
        ?User $visitor = null,
        ?string $sessionToken = null
    ): ?CreatorAttribution {
        // Self-clicks never generate attribution rows.
        if ($visitor && (int) $visitor->id === (int) $promoter->id) {
            return null;
        }

        $windowDays = max(1, (int) config('marketing.attribution.window_days', 7));

        return CreatorAttribution::create([
            'event_id' => $event->id,
            'promoter_user_id' => $promoter->id,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'visitor_user_id' => $visitor?->id,
            'referral_code' => $promoter->ensureReferralCode(),
            'session_token' => $sessionToken ?: Str::random(32),
            'expires_at' => now()->addDays($windowDays),
        ]);
    }

    /**
     * Resolve the promoter attribution for a checkout request.
     * Enforces strict anti-fraud guards: no self-referral, no same-phone referral.
     *
     * @return array{promoter: User, attribution: ?CreatorAttribution}|null
     */
    public function resolveForCheckout(
        Event $event,
        User $buyer,
        ?string $referralCode = null,
        ?int $attributionId = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $checkoutPhone = null
    ): ?array {
        if (! config('marketing.enabled', true)) {
            return null;
        }

        $campaign = $this->campaignFor($event);
        if (! $campaign->is_enabled) {
            return null;
        }

        $attribution = null;
        $promoter = null;

        if ($attributionId) {
            $attribution = CreatorAttribution::where('id', $attributionId)
                ->where('event_id', $event->id)
                ->whereNull('converted_purchase_id')
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->first();

            if ($attribution) {
                $promoter = User::find($attribution->promoter_user_id);
            }
        }

        if (! $promoter && $referralCode) {
            $code = strtoupper(trim($referralCode));
            if ($code !== '') {
                $promoter = User::where('referral_code', $code)->first();
            }
        }

        // Fall back to the buyer's most recent non-expired attribution touch for this event.
        if (! $promoter) {
            $attribution = CreatorAttribution::where('event_id', $event->id)
                ->where('visitor_user_id', $buyer->id)
                ->whereNull('converted_purchase_id')
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->latest('id')
                ->first();

            if ($attribution) {
                $promoter = User::find($attribution->promoter_user_id);
            }
        }

        if (! $promoter) {
            return null;
        }

        // Anti-fraud 1: Promoter cannot refer themselves.
        if ((int) $promoter->id === (int) $buyer->id) {
            return null;
        }

        // Anti-fraud 2: Checkout phone or buyer phone cannot match promoter's phone.
        $promoterPhone = User::normalisePhone($promoter->phone);
        $buyerPhone = User::normalisePhone($buyer->phone);
        $submittedPhone = User::normalisePhone($checkoutPhone);

        if ($promoterPhone !== null && ($promoterPhone === $buyerPhone || $promoterPhone === $submittedPhone)) {
            return null;
        }

        if (! $attribution) {
            $attribution = $this->recordTouch(
                $event,
                $promoter,
                $sourceType ?: 'link',
                $sourceId,
                $buyer
            );
        }

        return [
            'promoter' => $promoter,
            'attribution' => $attribution,
        ];
    }

    /**
     * Triggered inside PaymentFulfillmentService::finalizePaid when a purchase becomes paid.
     * Credits pending cashable UGX commission, awards instant ecosystem tokens + reputation,
     * and auto-issues the "Bring X, Go Free" milestone ticket when achieved.
     */
    public function handlePaidAttributedPurchase(TicketPurchase $purchase): void
    {
        if (! config('marketing.enabled', true)) {
            return;
        }

        if (! $purchase->referred_by_user_id || $purchase->status !== 'paid') {
            return;
        }

        // Only real paid purchases with positive base_total earn promoter commissions/milestones.
        if ((float) $purchase->base_total <= 0 || $purchase->payment_method === 'milestone_reward') {
            return;
        }

        $event = $purchase->relationLoaded('event') ? $purchase->event : $purchase->event()->first();
        $promoter = User::find($purchase->referred_by_user_id);

        if (! $event || ! $promoter || (int) $promoter->id === (int) $purchase->payerUserId()) {
            return;
        }

        $campaign = $this->campaignFor($event);
        if (! $campaign->is_enabled) {
            return;
        }

        // Atomic locked commission calculation & escrow so concurrent sales can never
        // overspend the organizer's budget cap or double-credit a purchase.
        $tokenBonus = max(0, (int) $campaign->token_bonus_per_sale);
        $clearingHours = (int) config('marketing.wallet.clearing_hours', 24);
        $clearsAt = $campaign->clearing_policy === EventMarketingCampaign::CLEARING_AFTER_EVENT && $event->matchingEndsAt()
            ? $event->matchingEndsAt()->copy()->addHours(12)
            : now()->addHours($clearingHours);

        $result = DB::transaction(function () use ($purchase, $event, $promoter, $campaign, $clearsAt) {
            /** @var TicketPurchase|null $lockedPurchase */
            $lockedPurchase = TicketPurchase::whereKey($purchase->id)->lockForUpdate()->first();
            if (! $lockedPurchase || (in_array($lockedPurchase->commission_status, ['pending', 'cleared'], true) && (float) $lockedPurchase->promoter_commission_amount > 0)) {
                return null;
            }

            /** @var EventMarketingCampaign $lockedCampaign */
            $lockedCampaign = EventMarketingCampaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            if (! $lockedCampaign->is_enabled) {
                return null;
            }

            // Count prior confirmed paid tickets driven by this promoter for this event (excluding this purchase).
            $priorTickets = $this->promoterTicketCountForEvent($event, $promoter, (int) $lockedPurchase->id);
            $qty = max(1, (int) ($lockedPurchase->quantity ?? 1));

            // Progressive organizer-funded commission (strictly from base_total, never from platform service_fee).
            $commission = $lockedCampaign->calculateProgressiveCommission(
                (float) $lockedPurchase->base_total,
                $qty,
                $priorTickets
            );

            $lockedPurchase->update([
                'promoter_commission_amount' => $commission,
                'commission_status' => $commission > 0 ? 'pending' : 'none',
                'commission_clears_at' => $commission > 0 ? $clearsAt : null,
            ]);

            if ($commission > 0) {
                $lockedCampaign->increment('total_commission_spent_ugx', $commission);
                $tierAfter = $lockedCampaign->progressiveTierStatus($priorTickets + $qty);
                $this->wallet->creditPendingCommission(
                    $promoter,
                    $commission,
                    $lockedPurchase,
                    "Tier {$tierAfter['tier_number']} ({$tierAfter['tier_label']}) commission for {$event->event_name}"
                );
            }

            return [
                'commission' => $commission,
                'tier' => $lockedCampaign->progressiveTierStatus($priorTickets + $qty),
            ];
        });

        if ($result === null) {
            return;
        }

        $commission = (float) $result['commission'];

        if ($tokenBonus > 0) {
            RewardService::earn(
                $promoter,
                $tokenBonus,
                "Fan promotion sale for {$event->event_name}",
                TicketPurchase::class,
                (int) $purchase->id,
                'promoter_sale_tokens:'.$purchase->id,
                ['event_id' => (int) $event->id, 'purchase_id' => (int) $purchase->id]
            );
            RewardService::recordReputation(
                $promoter,
                'promoter_ticket_sale',
                40,
                TicketPurchase::class,
                (int) $purchase->id,
                null,
                ['event_id' => (int) $event->id]
            );
        }

        if ($purchase->attribution_id) {
            CreatorAttribution::where('id', $purchase->attribution_id)
                ->whereNull('converted_purchase_id')
                ->update([
                    'converted_purchase_id' => $purchase->id,
                    'commission_amount' => $commission,
                    'tokens_awarded' => $tokenBonus,
                    'converted_at' => now(),
                ]);
        }

        $milestoneTicketIssued = $this->evaluateMilestoneReward($event, $campaign, $promoter);
        if ($milestoneTicketIssued) {
            RewardService::recordReputation(
                $promoter,
                'promoter_milestone_unlocked',
                100,
                Event::class,
                (int) $event->id,
                null,
                ['event_id' => (int) $event->id]
            );
        }

        $parts = [];
        $walletCurrency = strtoupper((string) config('marketing.wallet.currency', 'UGX'));
        if ($commission > 0) {
            $parts[] = $walletCurrency.' '.number_format($commission, 0).' cash commission';
        }
        if ($tokenBonus > 0) {
            $parts[] = '+'.$tokenBonus.' reward tokens';
        }
        $earnedText = $parts ? implode(' & ', $parts) : 'a promoter sale credit';

        Notification::record(
            'promoter_sale',
            $promoter,
            'Your Hype Sold a Ticket!',
            "Someone bought tickets to {$event->event_name} through your link. You earned {$earnedText}!"
                .($milestoneTicketIssued ? ' Plus, you just unlocked your FREE milestone ticket!' : ''),
            $event,
            $purchase->payer(),
            $event->activityPreview() + [
                'purchase_id' => (int) $purchase->id,
                'commission_amount' => $commission,
                'tokens_awarded' => $tokenBonus,
                'milestone_unlocked' => $milestoneTicketIssued,
            ],
            'success'
        );
    }

    /**
     * Count verified paid tickets driven by $promoter for $event.
     */
    public function promoterTicketCountForEvent(Event $event, User $promoter, ?int $excludePurchaseId = null): int
    {
        $query = TicketPurchase::where('event_id', $event->id)
            ->where('referred_by_user_id', $promoter->id)
            ->where('status', 'paid')
            ->where('base_total', '>', 0);

        if ($excludePurchaseId !== null) {
            $query->where('id', '!=', $excludePurchaseId);
        }

        return (int) $query->sum('quantity');
    }

    /**
     * Auto-issue a free ticket when a promoter hits the event's "Bring X, Go Free" milestone.
     */
    private function evaluateMilestoneReward(
        Event $event,
        EventMarketingCampaign $campaign,
        User $promoter
    ): bool {
        $target = $campaign->milestone_sales_target;
        if (! $target || $target <= 0) {
            return false;
        }

        if (PromoterMilestoneClaim::where('event_id', $event->id)->where('user_id', $promoter->id)->exists()) {
            return false;
        }

        $soldTickets = $this->promoterTicketCountForEvent($event, $promoter);
        if ($soldTickets < $target) {
            return false;
        }

        $tier = $campaign->milestone_reward_type === EventMarketingCampaign::REWARD_FREE_VIP && $event->isTierConfigured('vip')
            ? 'vip'
            : 'regular';

        try {
            $rewardPurchase = TicketPurchase::create([
                'user_id' => $promoter->id,
                'event_id' => $event->id,
                'ticket_type' => $tier,
                'quantity' => 1,
                'base_total' => 0,
                'service_fee' => 0,
                'total' => 0,
                'total_base' => 0,
                'currency' => config('app.currency', 'UGX'),
                'base_currency' => config('app.currency', 'UGX'),
                'payment_method' => 'milestone_reward',
                'external_id' => 'ms-'.$event->id.'-'.$promoter->id.'-'.Str::random(6),
                'status' => 'pending',
                'ticket_breakdown' => [$tier => ['quantity' => 1, 'unit_price' => 0]],
            ]);

            $completed = app(PaymentFulfillmentService::class)->completeFreePurchase($rewardPurchase);

            PromoterMilestoneClaim::create([
                'event_id' => $event->id,
                'user_id' => $promoter->id,
                'milestone_target' => $target,
                'sales_count_at_claim' => $soldTickets,
                'reward_type' => $campaign->milestone_reward_type,
                'ticket_purchase_id' => $completed->id,
                'claimed_at' => now(),
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Failed to issue promoter milestone reward ticket', [
                'event_id' => $event->id,
                'user_id' => $promoter->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
