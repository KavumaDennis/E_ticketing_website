<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\UserResource;
use App\Models\CreatorAttribution;
use App\Models\Event;
use App\Models\EventHypeChallenge;
use App\Models\EventMarketingCampaign;
use App\Models\EventMediaKitAsset;
use App\Models\EventSquadDrop;
use App\Models\Notification;
use App\Models\Organizer;
use App\Models\PromoterMilestoneClaim;
use App\Models\PromoterPayoutRequest;
use App\Models\PromoterWalletLedger;
use App\Models\TicketPurchase;
use App\Models\Trend;
use App\Models\User;
use App\Services\Marketing\AttributionService;
use App\Services\Marketing\PromoterWalletService;
use App\Services\Marketing\SquadDropService;
use App\Services\PaymentFulfillmentService;
use App\Services\RewardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class MarketingController extends ApiController
{
    public function __construct(
        private readonly AttributionService $attribution,
        private readonly PromoterWalletService $wallet
    ) {
    }

    /**
     * GET /api/v1/events/{event}/campaign
     * Public/authenticated view of an event's fan-marketing campaign + viewer's promoter progress.
     */
    public function showCampaign(Request $request, Event $event): JsonResponse
    {
        $campaign = $this->attribution->campaignFor($event);
        $user = $request->user();

        $myProgress = null;
        if ($user) {
            $code = $user->ensureReferralCode();
            $ticketsSold = $this->attribution->promoterTicketCountForEvent($event, $user);
            $cashEarned = (float) TicketPurchase::where('event_id', $event->id)
                ->where('referred_by_user_id', $user->id)
                ->where('status', 'paid')
                ->sum('promoter_commission_amount');
            $milestoneClaim = PromoterMilestoneClaim::where('event_id', $event->id)
                ->where('user_id', $user->id)
                ->first();

            $shareUrl = url('/e/'.$event->id.'?ref='.$code);
            $tierStatus = $campaign->progressiveTierStatus($ticketsSold);

            $myProgress = [
                'referral_code' => $code,
                'share_url' => $shareUrl,
                'deep_link' => 'akavaako://event/'.$event->id.'?ref='.$code,
                'tickets_sold' => $ticketsSold,
                'cash_earned_ugx' => round($cashEarned, 2),
                'milestone_target' => $campaign->milestone_sales_target,
                'milestone_unlocked' => $milestoneClaim !== null,
                'milestone_claimed_at' => optional($milestoneClaim?->claimed_at)->toIso8601String(),
                'remaining_for_milestone' => $campaign->milestone_sales_target
                    ? max(0, (int) $campaign->milestone_sales_target - $ticketsSold)
                    : 0,
                'tier_number' => $tierStatus['tier_number'],
                'tier_label' => $tierStatus['tier_label'],
                'current_effective_percent' => $tierStatus['current_effective_percent'],
                'next_tier_at' => $tierStatus['next_tier_at'],
                'next_tier_percent' => $tierStatus['next_tier_percent'],
                'tickets_to_next_tier' => $tierStatus['tickets_to_next_tier'],
            ];
        }

        $activeChallengesCount = EventHypeChallenge::where('event_id', $event->id)
            ->where('status', EventHypeChallenge::STATUS_ACTIVE)
            ->count();
        $mediaKitCount = EventMediaKitAsset::where('event_id', $event->id)->count();
        $topPromotersCount = TicketPurchase::where('event_id', $event->id)
            ->where('status', 'paid')
            ->whereNotNull('referred_by_user_id')
            ->distinct('referred_by_user_id')
            ->count('referred_by_user_id');

        $topPromoterRows = TicketPurchase::where('event_id', $event->id)
            ->where('status', 'paid')
            ->where('base_total', '>', 0)
            ->whereNotNull('referred_by_user_id')
            ->selectRaw('referred_by_user_id, SUM(quantity) as tickets_sold')
            ->groupBy('referred_by_user_id')
            ->orderByDesc('tickets_sold')
            ->limit(3)
            ->get();

        $topUsers = $topPromoterRows->isNotEmpty()
            ? User::whereIn('id', $topPromoterRows->pluck('referred_by_user_id'))->get()->keyBy('id')
            : collect();

        $topPromoters = $topPromoterRows->values()->map(function ($row, $index) use ($topUsers) {
            $u = $topUsers->get($row->referred_by_user_id);

            return [
                'rank' => $index + 1,
                'tickets_sold' => (int) $row->tickets_sold,
                'user' => UserResource::public($u),
            ];
        })->all();

        $activeSquadsCount = EventSquadDrop::where('event_id', $event->id)
            ->where(function ($q) {
                $q->where('status', EventSquadDrop::STATUS_UNLOCKED)
                    ->orWhere(function ($open) {
                        $open->where('status', EventSquadDrop::STATUS_OPEN)
                            ->where(function ($exp) {
                                $exp->whereNull('expires_at')->orWhere('expires_at', '>', now());
                            });
                    });
            })
            ->count();

        $mySquadModel = app(SquadDropService::class)->findViewerSquadForEvent((int) $event->id, $user);

        return $this->ok('Event marketing campaign retrieved.', [
            'campaign' => $this->serializeCampaign($campaign),
            'my_progress' => $myProgress,
            'my_squad' => $mySquadModel ? app(SquadDropController::class)->serializeSquad($mySquadModel, $user) : null,
            'active_squads_count' => $activeSquadsCount,
            'active_challenges_count' => $activeChallengesCount,
            'media_kit_count' => $mediaKitCount,
            'active_promoters_count' => $topPromotersCount,
            'top_promoters' => $topPromoters,
        ]);
    }

    /**
     * PUT /api/v1/events/{event}/campaign
     * Organizer configures fan-marketing bounty rates, milestone free tickets, and budget cap.
     */
    public function updateCampaign(Request $request, Event $event): JsonResponse
    {
        $this->assertCanManageEvent($request->user(), $event);

        $validated = $request->validate([
            'is_enabled' => 'sometimes|boolean',
            'squads_enabled' => 'sometimes|boolean',
            'commission_percent' => 'sometimes|numeric|min:0|max:35',
            'commission_fixed_ugx' => 'sometimes|nullable|numeric|min:0|max:500000',
            'token_bonus_per_sale' => 'sometimes|integer|min:0|max:10000',
            'milestone_sales_target' => 'sometimes|nullable|integer|min:1|max:50',
            'milestone_reward_type' => 'sometimes|in:free_regular_ticket,free_vip_ticket',
            'max_promoter_budget_ugx' => 'sometimes|nullable|numeric|min:0',
            'clearing_policy' => 'sometimes|in:after_24h,after_event',
            'squad_perk_tokens' => 'sometimes|integer|min:0|max:20000',
            'squad_min_size' => 'sometimes|integer|min:3|max:10',
            'squad_organizer_perk_label' => 'sometimes|nullable|string|max:160',
        ]);

        $campaign = $this->attribution->campaignFor($event);
        $campaign->update($validated);

        return $this->ok('Marketing campaign updated.', [
            'campaign' => $this->serializeCampaign($campaign->fresh()),
        ]);
    }

    /**
     * POST /api/v1/marketing/attribute
     * Records a fan-to-fan attribution touch when a user taps "Get Tickets" on a Trend,
     * Postcard, PULSE stream/moment, Squad, or referral deep link.
     */
    public function attribute(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'event_id' => 'required|integer|exists:events,id',
            'referral_code' => 'nullable|string|max:32',
            'promoter_user_id' => 'nullable|integer|exists:users,id',
            'source_type' => 'nullable|in:trend,postcard,pulse_stream,pulse_moment,link,squad',
            'source_id' => 'nullable|integer',
        ]);

        $event = Event::findOrFail($validated['event_id']);
        $promoter = null;

        if (! empty($validated['promoter_user_id'])) {
            $promoter = User::find((int) $validated['promoter_user_id']);
        } elseif (! empty($validated['referral_code'])) {
            $promoter = User::where('referral_code', strtoupper(trim((string) $validated['referral_code'])))->first();
        }

        if (! $promoter) {
            return $this->ok('No matching promoter found.', [
                'attributed' => false,
                'attribution_id' => null,
                'promoter' => null,
            ]);
        }

        $visitor = $request->user();
        if ($visitor && (int) $visitor->id === (int) $promoter->id) {
            return $this->ok('Self-referral ignored.', [
                'attributed' => false,
                'attribution_id' => null,
                'promoter' => null,
            ]);
        }

        $touch = $this->attribution->recordTouch(
            $event,
            $promoter,
            (string) ($validated['source_type'] ?? 'link'),
            isset($validated['source_id']) ? (int) $validated['source_id'] : null,
            $visitor
        );

        return $this->ok('Attribution recorded.', [
            'attributed' => $touch !== null,
            'attribution_id' => $touch?->id,
            'referral_code' => $promoter->ensureReferralCode(),
            'promoter' => UserResource::public($promoter),
        ], 201);
    }

    /**
     * GET /api/v1/promoter/dashboard
     * Dual-wallet Creator & Promoter Dashboard: cashable UGX + pending UGX + Ecosystem Tokens.
     */
    public function promoterDashboard(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Automatically clear any matured commissions for this user on dashboard view.
        $this->wallet->clearEligibleCommissions($user->id);
        $user->refresh();

        $referralCode = $user->ensureReferralCode();

        $attributedPurchases = TicketPurchase::where('referred_by_user_id', $user->id)
            ->where('status', 'paid')
            ->where('base_total', '>', 0);

        $lifetimeTicketsSold = (int) (clone $attributedPurchases)->sum('quantity');
        $lifetimeCashEarned = (float) (clone $attributedPurchases)->sum('promoter_commission_amount');
        $lifetimeClicks = (int) CreatorAttribution::where('promoter_user_id', $user->id)->count();
        $lifetimeConversions = (int) (clone $attributedPurchases)->count();

        // Active event campaigns the user has already promoted or driven sales for.
        $eventIds = CreatorAttribution::where('promoter_user_id', $user->id)
            ->select('event_id')
            ->distinct()
            ->pluck('event_id')
            ->merge(
                TicketPurchase::where('referred_by_user_id', $user->id)
                    ->where('status', 'paid')
                    ->select('event_id')
                    ->distinct()
                    ->pluck('event_id')
            )
            ->unique()
            ->take(10);

        $eventProgress = [];
        if ($eventIds->isNotEmpty()) {
            $events = Event::with(['marketingCampaign', 'media'])->whereIn('id', $eventIds)->get();
            foreach ($events as $event) {
                $campaign = $this->attribution->campaignFor($event);
                $sold = $this->attribution->promoterTicketCountForEvent($event, $user);
                $earned = (float) TicketPurchase::where('event_id', $event->id)
                    ->where('referred_by_user_id', $user->id)
                    ->where('status', 'paid')
                    ->sum('promoter_commission_amount');
                $claimed = PromoterMilestoneClaim::where('event_id', $event->id)
                    ->where('user_id', $user->id)
                    ->exists();
                $tierStatus = $campaign->progressiveTierStatus($sold);

                $eventProgress[] = [
                    'event_id' => (int) $event->id,
                    'event_name' => $event->event_name,
                    'event_date' => optional($event->event_date)->toDateString(),
                    'image' => $event->first_media_url,
                    'tickets_sold' => $sold,
                    'cash_earned_ugx' => round($earned, 2),
                    'commission_percent' => (float) $campaign->commission_percent,
                    'current_effective_percent' => $tierStatus['current_effective_percent'],
                    'tier_number' => $tierStatus['tier_number'],
                    'tier_label' => $tierStatus['tier_label'],
                    'next_tier_at' => $tierStatus['next_tier_at'],
                    'next_tier_percent' => $tierStatus['next_tier_percent'],
                    'tickets_to_next_tier' => $tierStatus['tickets_to_next_tier'],
                    'milestone_target' => $campaign->milestone_sales_target,
                    'milestone_unlocked' => $claimed,
                    'share_url' => url('/e/'.$event->id.'?ref='.$referralCode),
                ];
            }
        }

        $recentLedger = PromoterWalletLedger::where('user_id', $user->id)
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (PromoterWalletLedger $row) => $this->serializeLedger($row))
            ->values();

        $recentPayouts = PromoterPayoutRequest::where('user_id', $user->id)
            ->latest('id')
            ->limit(15)
            ->get()
            ->map(fn (PromoterPayoutRequest $row) => $this->serializePayout($row))
            ->values();

        return $this->ok('Promoter dashboard retrieved.', [
            'referral_code' => $referralCode,
            'wallet' => [
                'cash_balance_ugx' => round((float) $user->promoter_cash_balance, 2),
                'pending_balance_ugx' => round((float) $user->promoter_pending_balance, 2),
                'reward_tokens_balance' => (int) $user->reward_balance,
                'currency' => config('marketing.wallet.currency', 'UGX'),
                'min_payout_ugx' => (float) config('marketing.wallet.min_payout_ugx', 10000),
                'cash_to_tokens_bonus_percent' => (float) config('marketing.wallet.cash_to_tokens_bonus_percent', 10),
                'clearing_hours' => (int) config('marketing.wallet.clearing_hours', 24),
                'channels' => config('marketing.wallet.channels', ['mtn_momo', 'airtel_money']),
            ],
            'stats' => [
                'lifetime_tickets_sold' => $lifetimeTicketsSold,
                'lifetime_cash_earned_ugx' => round($lifetimeCashEarned, 2),
                'lifetime_clicks' => $lifetimeClicks,
                'lifetime_conversions' => $lifetimeConversions,
                'conversion_rate_percent' => $lifetimeClicks > 0
                    ? round(($lifetimeConversions / $lifetimeClicks) * 100, 1)
                    : 0.0,
                'milestones_unlocked' => PromoterMilestoneClaim::where('user_id', $user->id)->count(),
            ],
            'event_progress' => $eventProgress,
            'recent_ledger' => $recentLedger,
            'recent_payouts' => $recentPayouts,
        ]);
    }

    /**
     * GET /api/v1/promoter/ledger
     */
    public function promoterLedger(Request $request): JsonResponse
    {
        $rows = PromoterWalletLedger::where('user_id', $request->user()->id)
            ->latest('id')
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($rows, 'Promoter wallet ledger retrieved.', [
            'ledger' => array_map(fn ($r) => $this->serializeLedger($r), $rows->items()),
        ]);
    }

    /**
     * GET /api/v1/promoter/payouts
     */
    public function promoterPayouts(Request $request): JsonResponse
    {
        $rows = PromoterPayoutRequest::where('user_id', $request->user()->id)
            ->latest('id')
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($rows, 'Promoter payouts retrieved.', [
            'payouts' => array_map(fn ($r) => $this->serializePayout($r), $rows->items()),
        ]);
    }

    /**
     * POST /api/v1/promoter/payouts
     */
    public function requestPayout(Request $request): JsonResponse
    {
        $allowedChannels = implode(',', (array) config('marketing.wallet.channels', [
            'bank_transfer',
            'paypal',
            'wise',
            'mobile_money',
            'mtn_momo',
            'airtel_money',
        ]));

        $validated = $request->validate([
            'amount' => 'required|numeric|min:1000',
            'channel' => 'required|in:'.$allowedChannels,
            'phone' => 'required_without:destination|nullable|string|max:160',
            'destination' => 'required_without:phone|nullable|string|max:160',
            'account_name' => 'nullable|string|max:120',
            'currency' => 'nullable|string|max:5',
            'country_code' => 'nullable|string|max:8',
            'payout_details' => 'nullable|array',
        ]);

        $destination = trim((string) ($validated['destination'] ?? $validated['phone'] ?? ''));

        try {
            $payout = $this->wallet->requestPayout(
                $request->user(),
                (float) $validated['amount'],
                $validated['channel'],
                $destination,
                $validated['account_name'] ?? null,
                $validated['currency'] ?? null,
                $validated['country_code'] ?? null,
                $validated['payout_details'] ?? null
            );
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), [], 422);
        }

        $user = $request->user()->fresh();

        return $this->ok('Payout cashout requested.', [
            'payout' => $this->serializePayout($payout),
            'cash_balance_ugx' => round((float) $user->promoter_cash_balance, 2),
        ], 201);
    }

    /**
     * POST /api/v1/promoter/convert-tokens
     */
    public function convertToTokens(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:1000',
        ]);

        try {
            $result = $this->wallet->convertCashToTokens($request->user(), (float) $validated['amount']);
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), [], 422);
        }

        return $this->ok('Converted creator earnings to ecosystem reward tokens!', $result);
    }

    /**
     * GET /api/v1/admin/promoter-payouts
     */
    public function adminPayouts(Request $request): JsonResponse
    {
        $this->abortUnless((bool) $request->user()->is_admin, 'Admin access required.');

        $query = PromoterPayoutRequest::with('user')->latest('id');
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        $rows = $query->paginate(25);

        return $this->paged($rows, 'Promoter payout queue retrieved.', [
            'payouts' => array_map(fn (PromoterPayoutRequest $r) => $this->serializePayout($r, true), $rows->items()),
        ]);
    }

    /**
     * POST /api/v1/admin/promoter-payouts/{payout}/decide
     */
    public function adminDecidePayout(Request $request, PromoterPayoutRequest $payout): JsonResponse
    {
        $this->abortUnless((bool) $request->user()->is_admin, 'Admin access required.');

        $validated = $request->validate([
            'status' => 'required|in:processing,paid,rejected',
            'provider_reference' => 'nullable|string|max:120',
            'admin_note' => 'nullable|string|max:255',
        ]);

        try {
            $updated = $this->wallet->decidePayout(
                $payout,
                $request->user(),
                $validated['status'],
                $validated['provider_reference'] ?? null,
                $validated['admin_note'] ?? null
            );
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), [], 422);
        }

        return $this->ok('Payout status updated.', [
            'payout' => $this->serializePayout($updated->load('user'), true),
        ]);
    }

    /**
     * GET /api/v1/events/{event}/marketing/analytics
     * Organizer Fan-Marketing Studio Dashboard.
     */
    public function organizerAnalytics(Request $request, Event $event): JsonResponse
    {
        $this->assertCanManageEvent($request->user(), $event);

        $campaign = $this->attribution->campaignFor($event);

        $paidQuery = TicketPurchase::where('event_id', $event->id)
            ->where('status', 'paid')
            ->where('base_total', '>', 0);

        $totalTickets = (int) (clone $paidQuery)->sum('quantity');
        $totalRevenue = (float) (clone $paidQuery)->sum('base_total');

        $fanQuery = (clone $paidQuery)->whereNotNull('referred_by_user_id');
        $fanTickets = (int) (clone $fanQuery)->sum('quantity');
        $fanRevenue = (float) (clone $fanQuery)->sum('base_total');
        $commissionCommitted = (float) (clone $fanQuery)->sum('promoter_commission_amount');

        $directTickets = max(0, $totalTickets - $fanTickets);
        $directRevenue = max(0.0, round($totalRevenue - $fanRevenue, 2));

        $organicTrends = Trend::where('event_id', $event->id)->withCount('likes')->get();
        $trendsCount = $organicTrends->count();
        $trendsLikes = (int) $organicTrends->sum('likes_count');
        $trendsShares = (int) $organicTrends->sum('shares');
        $attributionClicks = (int) CreatorAttribution::where('event_id', $event->id)->count();

        $wishlistActive = \App\Models\EventWishlistItem::where('event_id', $event->id)
            ->where('status', \App\Models\EventWishlistItem::STATUS_ACTIVE);
        $wishlistCount = (int) (clone $wishlistActive)->count();
        $wishlistVipCount = (int) (clone $wishlistActive)->whereIn('preferred_ticket_type', ['vip', 'vvip'])->count();

        // Top Promoters Leaderboard for this event.
        $topRows = TicketPurchase::select(
            'referred_by_user_id',
            DB::raw('SUM(quantity) as tickets_sold'),
            DB::raw('SUM(base_total) as revenue_driven'),
            DB::raw('SUM(promoter_commission_amount) as commission_earned')
        )
            ->where('event_id', $event->id)
            ->where('status', 'paid')
            ->where('base_total', '>', 0)
            ->whereNotNull('referred_by_user_id')
            ->groupBy('referred_by_user_id')
            ->orderByDesc('tickets_sold')
            ->limit(20)
            ->get();

        $promoterIds = $topRows->pluck('referred_by_user_id')->all();
        $usersMap = User::whereIn('id', $promoterIds)->get()->keyBy('id');
        $trendsByUser = Trend::where('event_id', $event->id)
            ->whereIn('user_id', $promoterIds)
            ->select('user_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('user_id')
            ->pluck('cnt', 'user_id');

        $topPromoters = $topRows->map(function ($row) use ($usersMap, $trendsByUser) {
            $u = $usersMap->get($row->referred_by_user_id);

            return [
                'user' => UserResource::public($u),
                'tickets_sold' => (int) $row->tickets_sold,
                'revenue_driven_ugx' => round((float) $row->revenue_driven, 2),
                'commission_earned_ugx' => round((float) $row->commission_earned, 2),
                'trends_posted' => (int) ($trendsByUser[$row->referred_by_user_id] ?? 0),
            ];
        })->values();

        $squadQuery = EventSquadDrop::where('event_id', $event->id);
        $squadsTotalCount = (int) (clone $squadQuery)->count();
        $squadsUnlockedCount = (int) (clone $squadQuery)->where('status', EventSquadDrop::STATUS_UNLOCKED)->count();
        $avgSquadTarget = $squadsTotalCount > 0
            ? round((float) (clone $squadQuery)->avg('target_size'), 1)
            : 0.0;
        $squadPaidQuery = (clone $paidQuery)->whereNotNull('squad_drop_id');
        $squadDrivenTickets = (int) (clone $squadPaidQuery)->sum('quantity');
        $squadDrivenRevenue = round((float) (clone $squadPaidQuery)->sum('base_total'), 2);
        $recentSquads = EventSquadDrop::where('event_id', $event->id)
            ->with(['leader', 'members.user'])
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (EventSquadDrop $s) => app(SquadDropController::class)->serializeSquad($s, $request->user()))
            ->values();

        return $this->ok('Organizer fan marketing analytics retrieved.', [
            'event' => [
                'id' => (int) $event->id,
                'event_name' => $event->event_name,
                'event_date' => optional($event->event_date)->toDateString(),
                'image' => $event->first_media_url,
            ],
            'campaign' => $this->serializeCampaign($campaign),
            'summary' => [
                'total_tickets_sold' => $totalTickets,
                'fan_driven_tickets' => $fanTickets,
                'direct_tickets' => $directTickets,
                'fan_share_percent' => $totalTickets > 0 ? round(($fanTickets / $totalTickets) * 100, 1) : 0.0,
                'total_revenue_ugx' => round($totalRevenue, 2),
                'fan_driven_revenue_ugx' => round($fanRevenue, 2),
                'direct_revenue_ugx' => $directRevenue,
                'commission_committed_ugx' => round($commissionCommitted, 2),
                'organic_roi_multiple' => $commissionCommitted > 0 ? round($fanRevenue / $commissionCommitted, 1) : 0.0,
                'organic_trends_count' => $trendsCount,
                'organic_trends_likes' => $trendsLikes,
                'organic_trends_shares' => $trendsShares,
                'referral_clicks' => $attributionClicks,
                'active_challenges_count' => EventHypeChallenge::where('event_id', $event->id)->where('status', 'active')->count(),
                'media_kit_assets_count' => EventMediaKitAsset::where('event_id', $event->id)->count(),
                'squads_total_count' => $squadsTotalCount,
                'squads_unlocked_count' => $squadsUnlockedCount,
                'squad_driven_tickets' => $squadDrivenTickets,
                'squad_driven_revenue_ugx' => $squadDrivenRevenue,
                'avg_squad_target_size' => $avgSquadTarget,
                'wishlist_count' => $wishlistCount,
                'wishlist_vip_count' => $wishlistVipCount,
            ],
            'top_promoters' => $topPromoters,
            'squads' => $recentSquads,
        ]);
    }

    /**
     * POST /api/v1/events/{event}/marketing/wishlist-flash-offer
     * Organizer sends a time-limited promo code nudge to all fans with this event on their wish list.
     */
    public function sendWishlistFlashOffer(Request $request, Event $event): JsonResponse
    {
        $this->assertCanManageEvent($request->user(), $event);

        $validated = $request->validate([
            'discount_percent' => 'required|integer|min:5|max:50',
            'duration_hours' => 'nullable|integer|min:1|max:48',
            'message' => 'nullable|string|max:200',
        ]);

        $hours = (int) ($validated['duration_hours'] ?? 2);
        $discount = (int) $validated['discount_percent'];
        $code = 'WISH'.$event->id.strtoupper(Str::random(4));

        \App\Models\PromoCode::create([
            'event_id' => $event->id,
            'organizer_id' => $event->organizer_id,
            'code' => $code,
            'discount_type' => 'percentage',
            'discount_amount' => $discount,
            'usage_limit' => 250,
            'used_count' => 0,
            'expires_at' => now()->addHours($hours),
            'status' => true,
        ]);

        $wishers = \App\Models\EventWishlistItem::where('event_id', $event->id)
            ->where('status', \App\Models\EventWishlistItem::STATUS_ACTIVE)
            ->with('user')
            ->get();

        $notified = 0;
        foreach ($wishers as $item) {
            if (! $item->user) {
                continue;
            }
            $body = ! empty($validated['message'])
                ? trim($validated['message'])." Use code {$code} ({$discount}% off for {$hours}h)."
                : "Flash Wishlist Offer: {$discount}% off {$event->event_name} for {$hours}h! Use code {$code} at checkout.";

            Notification::record(
                'wishlist_flash_offer',
                $item->user,
                "{$discount}% Off Your Wish List Event!",
                $body,
                $event,
                $request->user(),
                ['event_id' => (int) $event->id, 'promo_code' => $code, 'discount_percent' => $discount],
                'success'
            );
            $notified++;
        }

        return $this->ok("Wishlist flash offer sent to {$notified} fans!", [
            'promo_code' => $code,
            'discount_percent' => $discount,
            'notified_count' => $notified,
            'expires_at' => now()->addHours($hours)->toIso8601String(),
        ], 201);
    }

    /**
     * POST /api/v1/events/{event}/marketing/reward-fan
     * 1-tap Organizer action to send a fan a free ticket, recognition tokens, or cash bonus.
     */
    public function organizerRewardFan(Request $request, Event $event): JsonResponse
    {
        $this->assertCanManageEvent($request->user(), $event);

        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'reward_type' => 'required|in:tokens,free_ticket,cash_bonus',
            'tokens' => 'nullable|integer|min:50|max:20000',
            'cash_ugx' => 'nullable|numeric|min:1000|max:1000000',
            'ticket_tier' => 'nullable|in:regular,vip,vvip',
            'note' => 'nullable|string|max:240',
        ]);

        $fan = User::findOrFail($validated['user_id']);
        $note = trim((string) ($validated['note'] ?? '')) ?: "Thank you for promoting {$event->event_name}!";

        $details = ['reward_type' => $validated['reward_type']];

        if ($validated['reward_type'] === 'tokens') {
            $tokens = (int) ($validated['tokens'] ?? 500);
            RewardService::earn(
                $fan,
                $tokens,
                "Organizer shoutout for {$event->event_name}: {$note}",
                Event::class,
                (int) $event->id,
                'org_fan_tok:'.$event->id.':'.$fan->id.':'.Str::random(6)
            );
            RewardService::recordReputation($fan, 'organizer_fan_reward', 25, Event::class, (int) $event->id);
            $details['tokens_awarded'] = $tokens;
            $body = "The organizer of {$event->event_name} rewarded you with +{$tokens} Akavaako tokens! \"{$note}\"";
        } elseif ($validated['reward_type'] === 'cash_bonus') {
            $cash = round((float) ($validated['cash_ugx'] ?? 10000), 2);
            $this->wallet->creditDirectCashPrize(
                $fan,
                $cash,
                "Organizer promoter bonus for {$event->event_name}",
                Event::class,
                (int) $event->id,
                'org_fan_cash:'.$event->id.':'.$fan->id.':'.Str::random(6)
            );
            $details['cash_awarded_ugx'] = $cash;
            $curr = strtoupper((string) config('marketing.wallet.currency', 'UGX'));
            $body = "The organizer of {$event->event_name} sent {$curr} ".number_format($cash, 0)." to your Creator Wallet! \"{$note}\"";
        } else {
            $tier = (string) ($validated['ticket_tier'] ?? 'regular');
            $purchase = TicketPurchase::create([
                'user_id' => $fan->id,
                'event_id' => $event->id,
                'ticket_type' => $tier,
                'quantity' => 1,
                'base_total' => 0,
                'service_fee' => 0,
                'total' => 0,
                'total_base' => 0,
                'currency' => config('app.currency', 'UGX'),
                'base_currency' => config('app.currency', 'UGX'),
                'payment_method' => 'organizer_comp',
                'external_id' => 'comp-'.$event->id.'-'.$fan->id.'-'.Str::random(6),
                'status' => 'pending',
                'ticket_breakdown' => [$tier => ['quantity' => 1, 'unit_price' => 0]],
            ]);
            $completed = app(PaymentFulfillmentService::class)->completeFreePurchase($purchase);
            $details['ticket_purchase_id'] = (int) $completed->id;
            $details['ticket_tier'] = $tier;
            $body = "The organizer of {$event->event_name} gifted you a complimentary ".strtoupper($tier)." pass for hyping the event! \"{$note}\"";
        }

        Notification::record(
            'organizer_fan_reward',
            $fan,
            'You Got Rewarded by the Organizer!',
            $body,
            $event,
            $request->user(),
            $event->activityPreview() + $details,
            'success'
        );

        return $this->ok('Fan promoter rewarded successfully.', $details, 201);
    }

    private function assertCanManageEvent(User $user, Event $event): void
    {
        if ($user->is_admin) {
            return;
        }

        $organizer = $event->relationLoaded('organizer') ? $event->organizer : $event->organizer()->first();
        $isOwner = $organizer && (int) $organizer->user_id === (int) $user->id;
        $isMember = $organizer && $organizer->hasRole($user, ['owner', 'admin', 'manager']);

        $this->abortUnless($isOwner || $isMember, 'Only the event organizer can manage this marketing campaign.');
    }

    private function serializeCampaign(EventMarketingCampaign $campaign): array
    {
        return [
            'id' => (int) $campaign->id,
            'event_id' => (int) $campaign->event_id,
            'is_enabled' => (bool) $campaign->is_enabled,
            'squads_enabled' => (bool) ($campaign->squads_enabled ?? true),
            'commission_percent' => (float) $campaign->commission_percent,
            'commission_fixed_ugx' => $campaign->commission_fixed_ugx !== null ? (float) $campaign->commission_fixed_ugx : null,
            'token_bonus_per_sale' => (int) $campaign->token_bonus_per_sale,
            'milestone_sales_target' => $campaign->milestone_sales_target !== null ? (int) $campaign->milestone_sales_target : null,
            'milestone_reward_type' => $campaign->milestone_reward_type,
            'max_promoter_budget_ugx' => $campaign->max_promoter_budget_ugx !== null ? (float) $campaign->max_promoter_budget_ugx : null,
            'total_commission_spent_ugx' => (float) $campaign->total_commission_spent_ugx,
            'remaining_budget_ugx' => $campaign->remainingBudget(),
            'clearing_policy' => $campaign->clearing_policy,
            'squad_perk_tokens' => $campaign->squad_perk_tokens !== null ? (int) $campaign->squad_perk_tokens : 1500,
            'squad_min_size' => $campaign->squad_min_size !== null ? (int) $campaign->squad_min_size : 3,
            'squad_organizer_perk_label' => $campaign->squad_organizer_perk_label,
        ];
    }

    private function serializeLedger(PromoterWalletLedger $row): array
    {
        return [
            'id' => (int) $row->id,
            'type' => $row->type,
            'amount' => (float) $row->amount,
            'balance_after' => (float) $row->balance_after,
            'pending_after' => (float) $row->pending_after,
            'reason' => $row->reason,
            'metadata' => $row->metadata,
            'created_at' => optional($row->created_at)->toIso8601String(),
        ];
    }

    private function serializePayout(PromoterPayoutRequest $row, bool $includeUser = false): array
    {
        $data = [
            'id' => (int) $row->id,
            'amount' => (float) $row->amount,
            'currency' => $row->currency,
            'country_code' => $row->country_code,
            'channel' => $row->channel,
            'phone' => $row->phone,
            'destination' => $row->phone,
            'account_name' => $row->account_name,
            'payout_details' => $row->payout_details,
            'status' => $row->status,
            'provider_reference' => $row->provider_reference,
            'admin_note' => $row->admin_note,
            'processed_at' => optional($row->processed_at)->toIso8601String(),
            'created_at' => optional($row->created_at)->toIso8601String(),
        ];

        if ($includeUser && $row->relationLoaded('user')) {
            $data['user'] = UserResource::public($row->user);
        }

        return $data;
    }
}
