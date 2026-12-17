<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Event;
use App\Models\EventCrowdPrompt;
use App\Models\EventHypeChallenge;
use App\Models\EventPassportStamp;
use App\Models\EventWishlistItem;
use App\Models\Message;
use App\Models\Notification;
use App\Models\PulseMoment;
use App\Models\PulseStream;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Models\VibeFlashDrop;
use App\Models\VibeFlashDropClaim;
use App\Models\VibeHeatSnapshot;
use App\Models\VibePoll;
use App\Models\WishlistGiftPool;
use App\Models\WishlistPoolContribution;
use App\Http\Resources\UserResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Akavaako Living Retention Ecosystem Service.
 *
 * Interconnects Verified Event Passports, Tastemaker Clout Tiers, Daily Vibe Polls,
 * Wishlist Group Chip-In Pools (+ In-Chat Gift Reveal), Vibe Map Flash Boost Drops,
 * In-The-Crowd Live Icebreakers & Vibe Twins, Morning-After Live Aftermovies,
 * and the Unified Home Live Pulse strip.
 */
class EngagementEcosystemService
{
    public function __construct(
        private readonly VibeHeatService $vibeHeat
    ) {
    }

    /**
     * Auto-mint a verified "I Was Actually There" Event Passport Stamp upon QR check-in.
     */
    public function mintPassportStamp(TicketCheckIn $checkIn): EventPassportStamp
    {
        $existing = EventPassportStamp::where('user_id', $checkIn->user_id)
            ->where('event_id', $checkIn->event_id)
            ->first();

        if ($existing) {
            return $existing;
        }

        $event = $checkIn->relationLoaded('event') ? $checkIn->event : $checkIn->event()->first();
        $ticket = $checkIn->relationLoaded('ticket') ? $checkIn->ticket : $checkIn->ticket()->first();

        $snapshot = VibeHeatSnapshot::where('entity_type', 'event')
            ->where('entity_id', $checkIn->event_id)
            ->first();

        $peakScore = (int) ($snapshot?->vibe_score ?? 0);
        $ticketType = strtolower((string) ($ticket?->ticket_type ?? 'regular'));

        $rarity = 'standard';
        if ($peakScore >= 75) {
            $rarity = 'on_fire';
        } elseif (in_array($ticketType, ['vip', 'vvip'], true)) {
            $rarity = 'vip';
        } elseif ($event && $event->startsAt() && $checkIn->checked_in_at && $checkIn->checked_in_at->lte($event->startsAt()->copy()->addMinutes(45))) {
            $rarity = 'early_bird';
        }

        $highlight = PulseMoment::where('event_id', $checkIn->event_id)
            ->where('moderation_status', 'approved')
            ->latest('id')
            ->first();

        $highlightUrl = $highlight
            ? asset('storage/'.ltrim($highlight->thumbnail_path ?: $highlight->media_path, '/'))
            : ($event?->first_media_url ?? null);

        return EventPassportStamp::create([
            'user_id' => $checkIn->user_id,
            'event_id' => $checkIn->event_id,
            'ticket_check_in_id' => $checkIn->id,
            'stamp_code' => 'PAS-'.strtoupper(Str::random(8)),
            'city' => $event?->city ?: ($snapshot?->city ?: null),
            'country' => $event?->country ?: ($snapshot?->country ?: null),
            'vibe_peak_score' => $peakScore,
            'rarity' => $rarity,
            'highlight_media_url' => $highlightUrl,
            'issued_at' => $checkIn->checked_in_at ?: now(),
        ]);
    }

    /**
     * Full Verified Event Passport + Outside Streak + Tastemaker profile for any user.
     */
    public function passportForUser(User $user): array
    {
        // Backfill any historical verified check-ins without a stamp yet.
        $missingCheckIns = TicketCheckIn::with(['event', 'ticket'])
            ->where('user_id', $user->id)
            ->whereNotIn('event_id', EventPassportStamp::where('user_id', $user->id)->select('event_id'))
            ->get();

        foreach ($missingCheckIns as $ci) {
            $this->mintPassportStamp($ci);
        }

        $stamps = EventPassportStamp::with(['event.media'])
            ->where('user_id', $user->id)
            ->orderByDesc('issued_at')
            ->get();

        $cities = $stamps->pluck('city')->filter()->unique()->values()->all();
        $countries = $stamps->pluck('country')->filter()->unique()->values()->all();
        $categories = $stamps
            ->map(fn ($s) => $s->event?->category)
            ->filter()
            ->countBy()
            ->sortDesc()
            ->take(3)
            ->keys()
            ->values()
            ->all();

        $outsideStreak = $this->computeOutsideStreakMonths($stamps->pluck('issued_at')->filter()->all());
        $tastemaker = $this->tastemakerProfile($user);

        return [
            'user' => UserResource::public($user),
            'verified_events_count' => $stamps->count(),
            'cities_count' => count($cities),
            'countries_count' => count($countries),
            'cities' => $cities,
            'countries' => $countries,
            'top_categories' => $categories,
            'outside_streak_months' => $outsideStreak,
            'tastemaker' => $tastemaker,
            'stamps' => $stamps->map(fn (EventPassportStamp $s) => [
                'id' => (int) $s->id,
                'event_id' => (int) $s->event_id,
                'event_name' => $s->event?->event_name ?? 'Event',
                'event_date' => optional($s->event?->event_date)->toDateString(),
                'category' => $s->event?->category ?? 'Event',
                'venue' => $s->event?->venue ?: $s->event?->location,
                'stamp_code' => $s->stamp_code,
                'city' => $s->city ?: 'Global',
                'country' => $s->country,
                'vibe_peak_score' => (int) $s->vibe_peak_score,
                'rarity' => $s->rarity,
                'highlight_media_url' => $s->highlight_media_url ?: $s->event?->first_media_url,
                'issued_at' => optional($s->issued_at)->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /**
     * Public Tastemaker ("Vibe Scout") rank & clout metrics.
     */
    public function tastemakerProfile(User $user): array
    {
        $ticketsDriven = (int) TicketPurchase::where('referred_by_user_id', $user->id)
            ->where('status', 'paid')
            ->where('base_total', '>', 0)
            ->sum('quantity');

        $verifiedEvents = (int) TicketCheckIn::where('user_id', $user->id)
            ->distinct('event_id')
            ->count('event_id');

        if ($ticketsDriven >= 50) {
            $tier = 'city_legend';
            $label = 'City Legend';
            $nextTier = null;
            $nextTarget = null;
        } elseif ($ticketsDriven >= 20) {
            $tier = 'crowd_starter';
            $label = 'Crowd Starter';
            $nextTier = 'City Legend';
            $nextTarget = 50;
        } elseif ($ticketsDriven >= 5) {
            $tier = 'plug';
            $label = 'The Plug';
            $nextTier = 'Crowd Starter';
            $nextTarget = 20;
        } elseif ($ticketsDriven >= 1 || $verifiedEvents >= 1) {
            $tier = 'scout';
            $label = 'Vibe Scout';
            $nextTier = 'The Plug';
            $nextTarget = 5;
        } else {
            $tier = 'explorer';
            $label = 'Explorer';
            $nextTier = 'Vibe Scout';
            $nextTarget = 1;
        }

        return [
            'tier' => $tier,
            'label' => $label,
            'tickets_driven' => $ticketsDriven,
            'verified_events' => $verifiedEvents,
            'next_tier' => $nextTier,
            'next_target' => $nextTarget,
        ];
    }

    /**
     * Weekly City (or Worldwide) Tastemakers Leaderboard.
     */
    public function weeklyTastemakers(?string $city = null): array
    {
        $since = now()->subDays(7);

        $query = TicketPurchase::query()
            ->join('events', 'events.id', '=', 'ticket_purchases.event_id')
            ->where('ticket_purchases.status', 'paid')
            ->where('ticket_purchases.base_total', '>', 0)
            ->whereNotNull('ticket_purchases.referred_by_user_id')
            ->where('ticket_purchases.paid_at', '>=', $since);

        if ($city && trim($city) !== '') {
            $query->whereRaw('LOWER(events.city) = ?', [strtolower(trim($city))]);
        }

        $rows = $query
            ->select(
                'ticket_purchases.referred_by_user_id',
                DB::raw('SUM(ticket_purchases.quantity) as weekly_tickets'),
                DB::raw('SUM(ticket_purchases.base_total) as weekly_revenue')
            )
            ->groupBy('ticket_purchases.referred_by_user_id')
            ->orderByDesc('weekly_tickets')
            ->limit(15)
            ->get();

        $users = User::whereIn('id', $rows->pluck('referred_by_user_id')->all())->get()->keyBy('id');

        return $rows->values()->map(function ($row, int $idx) use ($users) {
            $u = $users->get($row->referred_by_user_id);

            return [
                'rank' => $idx + 1,
                'user' => UserResource::public($u),
                'weekly_tickets_driven' => (int) $row->weekly_tickets,
                'weekly_revenue_driven' => round((float) $row->weekly_revenue, 2),
                'tastemaker' => $u ? $this->tastemakerProfile($u) : null,
            ];
        })->all();
    }

    /**
     * Contribute to a Wishlist Group Chip-In Pool ("Crowd-Fund My Ticket").
     * - Token-only contributions settle immediately on the server.
     * - Cash/Mobile-Money contributions initialize a Flutterwave checkout and only
     *   credit raised_amount, bonus tokens, and tickets after server-side verification.
     */
    public function contributeToWishlistPool(
        WishlistGiftPool $pool,
        User $contributor,
        float $amount,
        int $tokensToUse = 0,
        ?string $message = null,
        bool $isAnonymous = false
    ): array {
        if ($pool->status !== WishlistGiftPool::STATUS_OPEN) {
            throw new RuntimeException('This wishlist chip-in pool is already completed or closed.');
        }

        if ((int) $pool->recipient_user_id === (int) $contributor->id) {
            throw new RuntimeException('Share your chip-in pool with friends so they can surprise you!');
        }

        $remaining = max(0.0, round((float) $pool->target_amount - (float) $pool->raised_amount, 2));
        if ($remaining <= 0) {
            throw new RuntimeException('This wishlist chip-in pool is already funded.');
        }

        $cashAmount = round(min($remaining, max(0.0, $amount)), 2);

        if ($cashAmount <= 0 && $tokensToUse <= 0) {
            throw new RuntimeException('Enter a chip-in amount or tokens to contribute.');
        }

        // Token-only contribution settles atomically without Flutterwave
        if ($cashAmount <= 0 && $tokensToUse > 0) {
            return DB::transaction(function () use ($pool, $contributor, $tokensToUse, $message, $isAnonymous) {
                $lockedPool = WishlistGiftPool::with(['event', 'recipient', 'wishlistItem'])
                    ->whereKey($pool->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedPool->status !== WishlistGiftPool::STATUS_OPEN) {
                    throw new RuntimeException('This wishlist pool was just completed!');
                }

                $lockedUser = User::whereKey($contributor->id)->lockForUpdate()->firstOrFail();
                $availableTokens = (int) $lockedUser->reward_balance;
                $remainingNow = max(0.0, round((float) $lockedPool->target_amount - (float) $lockedPool->raised_amount, 2));
                $tokenValue = max(0.01, (float) config('rewards.token_value', 1));
                $maxTokensForRemaining = (int) ceil($remainingNow / $tokenValue);
                $spentTokens = min($tokensToUse, $availableTokens, $maxTokensForRemaining);

                if ($spentTokens <= 0) {
                    throw new RuntimeException('You do not have enough reward tokens to contribute.');
                }

                $lockedUser->reward_balance = max(0, $availableTokens - $spentTokens);
                $lockedUser->save();

                $effectiveContribution = round(min($remainingNow, $spentTokens * $tokenValue), 2);

                $contribution = WishlistPoolContribution::create([
                    'pool_id' => $lockedPool->id,
                    'contributor_user_id' => $contributor->id,
                    'amount' => $effectiveContribution,
                    'tokens_used' => $spentTokens,
                    'message' => $message ? trim($message) : null,
                    'is_anonymous' => $isAnonymous,
                    'payment_reference' => 'CHIP-TOK-'.strtoupper(Str::random(10)),
                    'status' => WishlistPoolContribution::STATUS_COMPLETED,
                    'paid_at' => now(),
                ]);

                $completion = $this->applyCompletedPoolContribution($lockedPool, $contribution, $contributor);

                return [
                    'pool' => $completion['pool'],
                    'contribution' => $contribution->fresh(),
                    'payment_link' => null,
                    'gifter_bonus_tokens' => $completion['gifter_bonus_tokens'],
                    'just_funded' => $completion['just_funded'],
                    'conversation_id' => $completion['conversation_id'],
                ];
            });
        }

        // Cash / Mobile Money contribution -> initialize Flutterwave checkout
        $txRef = 'CHIP-'.$pool->id.'-'.strtoupper(Str::random(10));
        $currency = $pool->currency ?: config('app.currency', 'UGX');

        $contribution = WishlistPoolContribution::create([
            'pool_id' => $pool->id,
            'contributor_user_id' => $contributor->id,
            'amount' => $cashAmount,
            'tokens_used' => 0,
            'message' => $message ? trim($message) : null,
            'is_anonymous' => $isAnonymous,
            'payment_reference' => $txRef,
            'status' => WishlistPoolContribution::STATUS_PENDING,
        ]);

        $flw = app(FlutterwaveService::class);
        $payment = $flw->initializePayment([
            'tx_ref' => $txRef,
            'amount' => $cashAmount,
            'currency' => $currency,
            'redirect_url' => route('flutterwave.callback'),
            'email' => $contributor->email,
            'phone' => $contributor->phone,
            'name' => $contributor->full_name ?: $contributor->username,
            'description' => "Chip-in for {$pool->recipient?->full_name}'s {$pool->event?->event_name} ticket",
            'meta' => [
                'pool_id' => $pool->id,
                'contribution_id' => $contribution->id,
                'contributor_id' => $contributor->id,
                'client' => 'mobile',
            ],
        ]);

        if (! isset($payment['status']) || $payment['status'] !== 'success') {
            $contribution->update(['status' => WishlistPoolContribution::STATUS_FAILED]);
            throw new RuntimeException('Failed to initialize chip-in payment. Please try again.');
        }

        return [
            'pool' => $pool->fresh(['contributions.contributor', 'event', 'recipient']),
            'contribution' => $contribution,
            'payment_link' => $payment['data']['link'],
            'gifter_bonus_tokens' => 0,
            'just_funded' => false,
            'conversation_id' => null,
        ];
    }

    /**
     * Verify a Flutterwave transaction for a pool contribution and apply it atomically.
     */
    public function verifyAndCompletePoolContribution(WishlistPoolContribution $contribution, string $transactionId): array
    {
        if ($contribution->status === WishlistPoolContribution::STATUS_COMPLETED) {
            return [
                'status' => 'completed',
                'verified' => true,
                'message' => 'Chip-in already confirmed.',
                'pool' => $contribution->pool->fresh(['contributions.contributor', 'event', 'recipient']),
                'contribution' => $contribution,
                'gifter_bonus_tokens' => (int) $contribution->bonus_tokens_awarded,
                'just_funded' => $contribution->pool->status === WishlistGiftPool::STATUS_FUNDED,
                'conversation_id' => null,
            ];
        }

        if ($contribution->status === WishlistPoolContribution::STATUS_FAILED) {
            return [
                'status' => 'failed',
                'verified' => false,
                'message' => 'Chip-in payment failed.',
                'pool' => $contribution->pool->fresh(['contributions.contributor', 'event', 'recipient']),
                'contribution' => $contribution,
                'gifter_bonus_tokens' => 0,
                'just_funded' => false,
                'conversation_id' => null,
            ];
        }

        $verification = app(FlutterwaveService::class)->verifyTransaction($transactionId);
        if (! $verification || ($verification['status'] ?? null) !== 'success') {
            return [
                'status' => 'pending',
                'verified' => false,
                'message' => 'Unable to confirm chip-in payment yet.',
                'pool' => $contribution->pool,
                'contribution' => $contribution,
                'gifter_bonus_tokens' => 0,
                'just_funded' => false,
                'conversation_id' => null,
            ];
        }

        $providerStatus = strtolower((string) ($verification['data']['status'] ?? ''));
        if ($providerStatus === 'failed' || $providerStatus === 'cancelled') {
            $this->markPoolContributionFailed($contribution);

            return [
                'status' => 'failed',
                'verified' => false,
                'message' => 'Chip-in payment '.$providerStatus.'.',
                'pool' => $contribution->pool,
                'contribution' => $contribution->fresh(),
                'gifter_bonus_tokens' => 0,
                'just_funded' => false,
                'conversation_id' => null,
            ];
        }

        if ($providerStatus !== 'successful') {
            return [
                'status' => 'pending',
                'verified' => false,
                'message' => 'Chip-in payment is still pending confirmation.',
                'pool' => $contribution->pool,
                'contribution' => $contribution,
                'gifter_bonus_tokens' => 0,
                'just_funded' => false,
                'conversation_id' => null,
            ];
        }

        $verifiedAmount = round((float) ($verification['data']['amount'] ?? 0), 2);
        $expectedAmount = round((float) $contribution->amount, 2);
        $verifiedTxRef = (string) ($verification['data']['tx_ref'] ?? '');

        if ($verifiedTxRef !== $contribution->payment_reference || abs($verifiedAmount - $expectedAmount) > 0.01) {
            $this->markPoolContributionFailed($contribution);

            return [
                'status' => 'failed',
                'verified' => false,
                'message' => 'Chip-in payment verification mismatch.',
                'pool' => $contribution->pool,
                'contribution' => $contribution->fresh(),
                'gifter_bonus_tokens' => 0,
                'just_funded' => false,
                'conversation_id' => null,
            ];
        }

        return DB::transaction(function () use ($contribution, $transactionId) {
            $lockedContribution = WishlistPoolContribution::whereKey($contribution->id)->lockForUpdate()->firstOrFail();
            if ($lockedContribution->status === WishlistPoolContribution::STATUS_COMPLETED) {
                return [
                    'status' => 'completed',
                    'verified' => true,
                    'message' => 'Chip-in already confirmed.',
                    'pool' => $lockedContribution->pool->fresh(['contributions.contributor', 'event', 'recipient']),
                    'contribution' => $lockedContribution,
                    'gifter_bonus_tokens' => (int) $lockedContribution->bonus_tokens_awarded,
                    'just_funded' => $lockedContribution->pool->status === WishlistGiftPool::STATUS_FUNDED,
                    'conversation_id' => null,
                ];
            }

            $lockedPool = WishlistGiftPool::with(['event', 'recipient', 'wishlistItem'])
                ->whereKey($lockedContribution->pool_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedContribution->update([
                'status' => WishlistPoolContribution::STATUS_COMPLETED,
                'flw_ref' => $transactionId,
                'paid_at' => now(),
            ]);

            $contributor = $lockedContribution->contributor_user_id
                ? User::find($lockedContribution->contributor_user_id)
                : null;

            $completion = $this->applyCompletedPoolContribution($lockedPool, $lockedContribution, $contributor);

            return [
                'status' => 'completed',
                'verified' => true,
                'message' => $completion['just_funded']
                    ? 'Ticket fully funded & sent as a Gift Reveal!'
                    : 'Chip-in confirmed! Thank you for contributing.',
                'pool' => $completion['pool'],
                'contribution' => $lockedContribution->fresh(),
                'gifter_bonus_tokens' => $completion['gifter_bonus_tokens'],
                'just_funded' => $completion['just_funded'],
                'conversation_id' => $completion['conversation_id'],
            ];
        });
    }

    public function markPoolContributionFailed(WishlistPoolContribution $contribution): void
    {
        if ($contribution->status === WishlistPoolContribution::STATUS_PENDING) {
            $contribution->update(['status' => WishlistPoolContribution::STATUS_FAILED]);
        }
    }

    /**
     * Convert an expired/unfunded open pool's raised amount into Akavaako Event Wallet
     * reward tokens for the recipient so zero friend contributions are lost.
     */
    public function creditExpiredPoolToWallet(WishlistGiftPool $pool): WishlistGiftPool
    {
        return DB::transaction(function () use ($pool) {
            $lockedPool = WishlistGiftPool::with(['recipient', 'event'])
                ->whereKey($pool->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPool->status !== WishlistGiftPool::STATUS_OPEN) {
                return $lockedPool;
            }

            $raised = round((float) $lockedPool->raised_amount, 2);
            $tokenValue = max(0.01, (float) config('rewards.token_value', 1));
            $creditTokens = $raised > 0 ? (int) round($raised / $tokenValue) : 0;

            if ($creditTokens > 0 && $lockedPool->recipient) {
                RewardService::earn(
                    $lockedPool->recipient,
                    $creditTokens,
                    "Chip-in pool credit from {$lockedPool->event?->event_name}",
                    WishlistGiftPool::class,
                    (int) $lockedPool->id,
                    'wishlist_pool_credit:'.$lockedPool->id
                );

                Notification::record(
                    'wishlist_pool_credited',
                    $lockedPool->recipient,
                    'Chip-In Funds Credited!',
                    "{$creditTokens} reward tokens from your {$lockedPool->event?->event_name} chip-in pool were added to your wallet!",
                    $lockedPool->event ?: $lockedPool,
                    null,
                    ['pool_id' => (int) $lockedPool->id, 'tokens' => $creditTokens],
                    'success'
                );
            }

            $lockedPool->update([
                'status' => $creditTokens > 0 ? WishlistGiftPool::STATUS_CREDITED : WishlistGiftPool::STATUS_EXPIRED,
                'fallback_credit_tokens' => $creditTokens,
            ]);

            return $lockedPool->fresh(['contributions.contributor', 'event', 'recipient']);
        });
    }

    private function applyCompletedPoolContribution(
        WishlistGiftPool $lockedPool,
        WishlistPoolContribution $contribution,
        ?User $contributor
    ): array {
        $effectiveContribution = (float) $contribution->amount;
        $newRaised = round((float) $lockedPool->raised_amount + $effectiveContribution, 2);
        $lockedPool->raised_amount = $newRaised;

        $gifterBonusTokens = 0;
        if ($contributor && (int) $contributor->id !== (int) $lockedPool->recipient_user_id) {
            $gifterBonusTokens = (int) max(50, min(1500, floor($effectiveContribution / 200)));
            RewardService::earn(
                $contributor,
                $gifterBonusTokens,
                "Chipped in for {$lockedPool->recipient?->full_name}'s {$lockedPool->event?->event_name} ticket",
                WishlistPoolContribution::class,
                (int) $contribution->id,
                'wishlist_pool_chip:'.$contribution->id
            );
            $contribution->update(['bonus_tokens_awarded' => $gifterBonusTokens]);
        }

        $justFunded = false;
        $giftConversationId = null;

        if ($newRaised >= (float) $lockedPool->target_amount && $lockedPool->status === WishlistGiftPool::STATUS_OPEN) {
            $justFunded = true;
            $lockedPool->status = WishlistGiftPool::STATUS_FUNDED;
            $lockedPool->funded_at = now();

            $qty = max(1, (int) ($lockedPool->desired_quantity ?: 1));
            $tier = $lockedPool->ticket_tier ?: 'regular';
            $isAnon = (bool) $contribution->is_anonymous;
            $giftMessage = $contribution->message
                ?: ($lockedPool->occasion_label
                    ? "Happy {$lockedPool->occasion_label}! Your friends funded your ticket!"
                    : 'Your friends chipped in and funded your wishlist ticket!');

            $purchase = TicketPurchase::create([
                'user_id' => $lockedPool->recipient_user_id,
                'gifted_by_user_id' => $contributor?->id,
                'wishlist_item_id' => $lockedPool->wishlist_item_id,
                'event_id' => $lockedPool->event_id,
                'ticket_type' => $tier,
                'quantity' => $qty,
                'base_total' => 0,
                'service_fee' => 0,
                'total' => 0,
                'total_base' => 0,
                'currency' => $lockedPool->currency ?: config('app.currency', 'UGX'),
                'base_currency' => $lockedPool->currency ?: config('app.currency', 'UGX'),
                'payment_method' => 'wishlist_pool',
                'external_id' => 'wpool-'.$lockedPool->id.'-'.Str::random(6),
                'status' => 'pending',
                'gift_message' => $giftMessage,
                'is_anonymous_gift' => $isAnon,
                'ticket_breakdown' => [$tier => ['quantity' => $qty, 'unit_price' => 0]],
            ]);

            $completed = app(PaymentFulfillmentService::class)->completeFreePurchase($purchase);
            $lockedPool->fulfilled_purchase_id = $completed->id;

            if ($lockedPool->wishlistItem) {
                $lockedPool->wishlistItem->update([
                    'status' => EventWishlistItem::STATUS_FULFILLED,
                    'fulfilled_quantity' => max($qty, (int) $lockedPool->wishlistItem->fulfilled_quantity + $qty),
                    'fulfilled_by_user_id' => $contributor?->id,
                    'fulfilled_at' => now(),
                ]);
            }

            if ($contributor) {
                $giftConversationId = $this->sendGiftRevealMessage($lockedPool, $contributor, $contribution->message, $isAnon);
            }
        }

        $lockedPool->save();

        if ($lockedPool->recipient && (! $contributor || (int) $lockedPool->recipient_user_id !== (int) $contributor->id)) {
            $actor = $contribution->is_anonymous ? null : $contributor;
            $who = $contribution->is_anonymous
                ? 'A secret friend'
                : ($contributor?->full_name ?: ($contributor?->username ?: ($contribution->guest_name ?: 'A friend')));
            $eventName = $lockedPool->event?->event_name ?: 'your wishlist event';
            Notification::record(
                $justFunded ? 'wishlist_pool_funded' : 'wishlist_pool_contribution',
                $lockedPool->recipient,
                $justFunded ? 'Wishlist ticket funded!' : 'New wishlist chip-in',
                $justFunded
                    ? $who.' completed your chip-in pool for '.$eventName.'!'
                    : $who.' chipped in toward your ticket for '.$eventName.'.',
                $lockedPool->event ?: $lockedPool,
                $actor,
                [
                    'event_id' => (int) $lockedPool->event_id,
                    'event_name' => $lockedPool->event?->event_name,
                    'pool_id' => (int) $lockedPool->id,
                    'conversation_id' => $giftConversationId,
                ],
                'success'
            );
        }

        return [
            'pool' => $lockedPool->fresh(['contributions.contributor', 'event', 'recipient']),
            'gifter_bonus_tokens' => $gifterBonusTokens,
            'just_funded' => $justFunded,
            'conversation_id' => $giftConversationId,
        ];
    }

    /**
     * Find "Vibe Twins" — users who share overlapping Wishlist events and/or Verified Passport shows.
     */
    public function vibeTwinsForUser(User $user): array
    {
        $myWishlistIds = EventWishlistItem::where('user_id', $user->id)
            ->pluck('event_id')
            ->unique()
            ->all();

        $myVerifiedIds = TicketCheckIn::where('user_id', $user->id)
            ->pluck('event_id')
            ->unique()
            ->all();

        if (empty($myWishlistIds) && empty($myVerifiedIds)) {
            return [];
        }

        $candidates = [];

        if (! empty($myWishlistIds)) {
            $sharedWishes = EventWishlistItem::whereIn('event_id', $myWishlistIds)
                ->where('user_id', '!=', $user->id)
                ->where('visibility', '!=', 'private')
                ->get();

            foreach ($sharedWishes as $row) {
                $candidates[$row->user_id]['wishlist'][] = (int) $row->event_id;
            }
        }

        if (! empty($myVerifiedIds)) {
            $sharedStamps = TicketCheckIn::whereIn('event_id', $myVerifiedIds)
                ->where('user_id', '!=', $user->id)
                ->get();

            foreach ($sharedStamps as $row) {
                $candidates[$row->user_id]['verified'][] = (int) $row->event_id;
            }
        }

        if (empty($candidates)) {
            return [];
        }

        $candidateIds = array_keys($candidates);
        $users = User::whereIn('id', $candidateIds)->get()->keyBy('id');
        $allEventIds = collect($candidates)
            ->flatMap(fn ($c) => array_merge($c['wishlist'] ?? [], $c['verified'] ?? []))
            ->unique()
            ->all();
        $events = Event::whereIn('id', $allEventIds)->get()->keyBy('id');

        $twins = [];
        foreach ($candidates as $otherId => $overlap) {
            $other = $users->get($otherId);
            if (! $other || $user->hasBlocked($otherId) || $other->hasBlocked($user->id)) {
                continue;
            }

            $sharedWishIds = array_values(array_unique($overlap['wishlist'] ?? []));
            $sharedPastIds = array_values(array_unique($overlap['verified'] ?? []));
            $totalShared = count($sharedWishIds) + count($sharedPastIds);
            $chemistryScore = min(99, 55 + (count($sharedPastIds) * 14) + (count($sharedWishIds) * 10));

            $twins[] = [
                'user' => UserResource::public($other),
                'chemistry_percent' => $chemistryScore,
                'shared_wishlist_count' => count($sharedWishIds),
                'shared_verified_count' => count($sharedPastIds),
                'total_overlap' => $totalShared,
                'shared_event_names' => collect(array_merge($sharedWishIds, $sharedPastIds))
                    ->unique()
                    ->take(3)
                    ->map(fn ($id) => $events->get($id)?->event_name)
                    ->filter()
                    ->values()
                    ->all(),
            ];
        }

        usort($twins, fn ($a, $b) => $b['chemistry_percent'] <=> $a['chemistry_percent']);

        return array_slice($twins, 0, 12);
    }

    /**
     * Compile the swipeable "Morning-After Live Aftermovie" Auto-Recap for an Event.
     */
    public function eventAftermovie(Event $event, ?User $viewer = null): array
    {
        $snapshot = VibeHeatSnapshot::where('entity_type', 'event')
            ->where('entity_id', $event->id)
            ->first();

        $totalCheckins = (int) TicketCheckIn::where('event_id', $event->id)
            ->distinct('user_id')
            ->count('user_id');

        $totalStreams = (int) PulseStream::where('event_id', $event->id)->count();
        $totalMoments = (int) PulseMoment::where('event_id', $event->id)
            ->where('moderation_status', 'approved')
            ->count();

        $topMoments = PulseMoment::with('user')
            ->where('event_id', $event->id)
            ->where('moderation_status', 'approved')
            ->withCount('reactions')
            ->orderByDesc('reactions_count')
            ->latest('id')
            ->limit(6)
            ->get()
            ->map(fn (PulseMoment $m) => [
                'id' => (int) $m->id,
                'media_type' => $m->media_type,
                'url' => asset('storage/'.ltrim($m->media_path, '/')),
                'thumbnail_url' => $m->thumbnail_path ? asset('storage/'.ltrim($m->thumbnail_path, '/')) : null,
                'caption' => $m->caption,
                'reactions_count' => (int) ($m->reactions_count ?? 0),
                'creator' => UserResource::public($m->user),
            ])
            ->values()
            ->all();

        $myStamp = null;
        $friendsWhoAttended = [];
        $shareUrl = url('/e/'.$event->id);

        if ($viewer) {
            $shareUrl = url('/e/'.$event->id.'?ref='.$viewer->ensureReferralCode());

            $stamp = EventPassportStamp::where('user_id', $viewer->id)
                ->where('event_id', $event->id)
                ->first();
            if (! $stamp) {
                $ci = TicketCheckIn::where('user_id', $viewer->id)->where('event_id', $event->id)->first();
                if ($ci) {
                    $stamp = $this->mintPassportStamp($ci);
                }
            }
            if ($stamp) {
                $myStamp = [
                    'stamp_code' => $stamp->stamp_code,
                    'rarity' => $stamp->rarity,
                    'vibe_peak_score' => (int) $stamp->vibe_peak_score,
                    'issued_at' => optional($stamp->issued_at)->toIso8601String(),
                ];
            }

            $followingIds = $viewer->following()->pluck('following_id')->all();
            if (! empty($followingIds)) {
                $friendIds = TicketCheckIn::where('event_id', $event->id)
                    ->whereIn('user_id', $followingIds)
                    ->distinct()
                    ->pluck('user_id')
                    ->take(6)
                    ->all();
                $friendsWhoAttended = UserResource::many(User::whereIn('id', $friendIds)->get());
            }
        }

        return [
            'event' => [
                'id' => (int) $event->id,
                'event_name' => $event->event_name,
                'category' => $event->category,
                'venue' => $event->venue ?: $event->location,
                'city' => $event->city ?: 'Global',
                'country' => $event->country,
                'event_date' => optional($event->event_date)->toDateString(),
                'image' => $event->first_media_url,
            ],
            'stats' => [
                'peak_vibe_score' => (int) ($snapshot?->vibe_score ?? ($totalCheckins > 0 ? 65 : 0)),
                'verified_attendees' => $totalCheckins,
                'total_streams' => $totalStreams,
                'total_moments' => $totalMoments,
            ],
            'top_moments' => $topMoments,
            'my_stamp' => $myStamp,
            'friends_attended' => $friendsWhoAttended,
            'share_url' => $shareUrl,
            'share_caption' => "My night at {$event->event_name}! 🔥 Verified on Akavaako — catch the next one here: {$shareUrl}",
        ];
    }

    /**
     * Unified "Live Pulse Bar" payload for HomeScreen — interconnects all 8 pillars on app open.
     */
    public function homeLivePulse(?User $viewer = null): array
    {
        $items = [];

        // 1. Live PULSE Streams happening right now
        $liveStreams = PulseStream::with(['event.media', 'user'])
            ->where('status', PulseStream::STATUS_ACTIVE)
            ->where('moderation_status', '!=', PulseStream::MODERATION_TERMINATED)
            ->orderByDesc('viewer_count')
            ->limit(3)
            ->get();

        foreach ($liveStreams as $stream) {
            if (! $stream->event) {
                continue;
            }
            $items[] = [
                'id' => 'live-stream-'.$stream->id,
                'kind' => 'live_stream',
                'badge' => 'LIVE PULSE',
                'title' => $stream->event->event_name,
                'subtitle' => ($stream->user?->full_name ?: 'Attendee').' · '.(int) $stream->viewer_count.' watching',
                'image' => $stream->event->first_media_url,
                'event_id' => (int) $stream->event_id,
                'target_id' => (int) $stream->id,
            ];
        }

        // 2. Active Vibe Map Flash Boost Drops
        $flashDrops = VibeFlashDrop::with('event.media')
            ->where('status', VibeFlashDrop::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('id')
            ->limit(3)
            ->get();

        foreach ($flashDrops as $drop) {
            if (! $drop->event) {
                continue;
            }
            $left = max(0, (int) $drop->max_claims - (int) $drop->claims_count);
            $items[] = [
                'id' => 'flash-drop-'.$drop->id,
                'kind' => 'flash_drop',
                'badge' => 'FLASH DROP',
                'title' => $drop->title,
                'subtitle' => $drop->event->event_name." · {$left} left",
                'image' => $drop->event->first_media_url,
                'event_id' => (int) $drop->event_id,
                'target_id' => (int) $drop->id,
            ];
        }

        // 3. Active "Vote My Move" Weekend Polls
        $polls = VibePoll::with(['user', 'options'])
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('id')
            ->limit(3)
            ->get();

        foreach ($polls as $poll) {
            $votes = (int) $poll->options->sum('votes_count');
            $items[] = [
                'id' => 'vibe-poll-'.$poll->id,
                'kind' => 'vibe_poll',
                'badge' => 'VOTE MY MOVE',
                'title' => $poll->question,
                'subtitle' => ($poll->user?->full_name ?: 'Friend')." · {$votes} vote".($votes === 1 ? '' : 's'),
                'image' => $poll->user?->getProfilePhotoUrlAttribute(),
                'event_id' => $poll->options->first()?->event_id ? (int) $poll->options->first()->event_id : null,
                'target_id' => (int) $poll->id,
            ];
        }

        // 4. Open Wishlist Chip-In Pools
        $pools = WishlistGiftPool::with(['recipient', 'event.media'])
            ->where('status', WishlistGiftPool::STATUS_OPEN)
            ->latest('id')
            ->limit(3)
            ->get();

        foreach ($pools as $pool) {
            $pct = $pool->target_amount > 0 ? min(100, (int) round(($pool->raised_amount / $pool->target_amount) * 100)) : 0;
            $items[] = [
                'id' => 'wishlist-pool-'.$pool->id,
                'kind' => 'wishlist_pool',
                'badge' => $pool->occasion_label ? strtoupper($pool->occasion_label) : 'CHIP IN',
                'title' => ($pool->recipient?->first_name ?: 'Friend')."'s ".$pool->event?->event_name,
                'subtitle' => "{$pct}% funded · Help surprise them",
                'image' => $pool->event?->first_media_url,
                'event_id' => (int) $pool->event_id,
                'target_id' => (int) $pool->id,
            ];
        }

        // 5. Active Hype Challenge prize pools
        $challenges = EventHypeChallenge::with('event.media')
            ->where('status', EventHypeChallenge::STATUS_ACTIVE)
            ->latest('id')
            ->limit(2)
            ->get();

        foreach ($challenges as $ch) {
            $items[] = [
                'id' => 'challenge-'.$ch->id,
                'kind' => 'hype_challenge',
                'badge' => 'HYPE CHALLENGE',
                'title' => $ch->title,
                'subtitle' => $ch->prize_summary,
                'image' => $ch->event?->first_media_url,
                'event_id' => (int) $ch->event_id,
                'target_id' => (int) $ch->id,
            ];
        }

        $viewerSummary = null;
        if ($viewer) {
            $stamps = EventPassportStamp::where('user_id', $viewer->id)->pluck('issued_at')->filter()->all();
            $latestStamp = EventPassportStamp::with('event')->where('user_id', $viewer->id)->latest('issued_at')->first();
            $viewerSummary = [
                'outside_streak_months' => $this->computeOutsideStreakMonths($stamps),
                'verified_events_count' => count($stamps),
                'tastemaker' => $this->tastemakerProfile($viewer),
                'latest_aftermovie_event_id' => $latestStamp?->event_id ? (int) $latestStamp->event_id : null,
                'latest_aftermovie_event_name' => $latestStamp?->event?->event_name,
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'viewer' => $viewerSummary,
            'items' => $items,
        ];
    }

    private function sendGiftRevealMessage(
        WishlistGiftPool $pool,
        User $sender,
        ?string $note,
        bool $isAnonymous
    ): ?int {
        try {
            $recipientId = (int) $pool->recipient_user_id;
            $senderId = (int) $sender->id;

            $conversation = Conversation::where('is_group', false)
                ->whereNull('match_id')
                ->whereHas('participants', fn ($q) => $q->where('user_id', $senderId))
                ->whereHas('participants', fn ($q) => $q->where('user_id', $recipientId))
                ->first();

            if (! $conversation) {
                $conversation = Conversation::create(['is_group' => false]);
                ConversationParticipant::create(['conversation_id' => $conversation->id, 'user_id' => $senderId]);
                ConversationParticipant::create(['conversation_id' => $conversation->id, 'user_id' => $recipientId]);
            }

            $contributorsCount = (int) $pool->contributions()->distinct('contributor_user_id')->count('contributor_user_id');

            $payload = [
                'pool_id' => (int) $pool->id,
                'event_id' => (int) $pool->event_id,
                'event_name' => $pool->event?->event_name ?? 'Event',
                'event_image' => $pool->event?->first_media_url,
                'ticket_tier' => strtoupper((string) ($pool->ticket_tier ?: 'regular')),
                'occasion' => $pool->occasion_label ?: 'Wishlist Surprise',
                'contributors_count' => max(1, $contributorsCount),
                'note' => $note ?: 'Your friends chipped in and unlocked your ticket!',
                'is_anonymous' => $isAnonymous,
            ];

            Message::create([
                'conversation_id' => $conversation->id,
                'sender_id' => $senderId,
                'event_id' => $pool->event_id,
                'type' => 'gift_reveal',
                'body' => json_encode($payload),
            ]);

            $conversation->touch();

            return (int) $conversation->id;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Consecutive calendar months (ending with current or previous month) with >= 1 verified check-in.
     *
     * @param  array<int, Carbon|string>  $dates
     */
    private function computeOutsideStreakMonths(array $dates): int
    {
        if (empty($dates)) {
            return 0;
        }

        $months = collect($dates)
            ->map(fn ($d) => Carbon::parse($d)->format('Y-m'))
            ->unique()
            ->sortDesc()
            ->values();

        $cursor = now()->startOfMonth();
        if (! $months->contains($cursor->format('Y-m'))) {
            $cursor = $cursor->copy()->subMonth();
            if (! $months->contains($cursor->format('Y-m'))) {
                return 0;
            }
        }

        $streak = 0;
        while ($months->contains($cursor->format('Y-m'))) {
            $streak++;
            $cursor = $cursor->copy()->subMonth();
        }

        return $streak;
    }
}
