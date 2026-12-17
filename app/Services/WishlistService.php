<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventWishlistItem;
use App\Models\Notification;
use App\Models\TicketGiftOrder;
use App\Models\TicketPurchase;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Event Wish List & Surprise Ticket Gifting service.
 *
 * Responsibilities:
 *  - Privacy-checked visibility of a user's wish list (public / followers / friends / private).
 *  - Multi-event & single-event surprise gift quoting and checkout (allowing a friend to
 *    gift tickets from a wish list AND/OR additional events in a single payment).
 *  - Atomic fulfillment: marks wish list items fulfilled, awards bonus wishlist-gifting
 *    reward tokens to the gifter via RewardEngine, and notifies both recipient & gifter.
 */
class WishlistService
{
    public function __construct(
        private readonly FlutterwaveService $flutterwave,
        private readonly PaymentFulfillmentService $fulfillment,
        private readonly FxService $fx,
    ) {
    }

    public static function canViewItem(EventWishlistItem $item, ?User $viewer): bool
    {
        if ($viewer && (int) $viewer->id === (int) $item->user_id) {
            return true;
        }

        $owner = $item->relationLoaded('user') ? $item->user : $item->user()->first();
        if (! $owner) {
            return false;
        }

        if ($viewer && ($viewer->hasBlocked($owner->id) || $owner->hasBlocked($viewer->id))) {
            return false;
        }

        return match ($item->visibility) {
            EventWishlistItem::VISIBILITY_PUBLIC => true,
            EventWishlistItem::VISIBILITY_FOLLOWERS => $viewer !== null && $viewer->isFollowing($owner->id),
            EventWishlistItem::VISIBILITY_FRIENDS => $viewer !== null && $viewer->isFriendsWith($owner->id),
            EventWishlistItem::VISIBILITY_PRIVATE => false,
            default => false,
        };
    }

    /**
     * Allowed visibility values when $viewer browses $owner's wish list.
     *
     * @return list<string>
     */
    public static function allowedVisibilitiesFor(User $owner, ?User $viewer): array
    {
        if ($viewer && (int) $viewer->id === (int) $owner->id) {
            return EventWishlistItem::VISIBILITIES;
        }

        if ($viewer && ($viewer->hasBlocked($owner->id) || $owner->hasBlocked($viewer->id))) {
            return [];
        }

        $allowed = [EventWishlistItem::VISIBILITY_PUBLIC];

        if ($viewer && $viewer->isFollowing($owner->id)) {
            $allowed[] = EventWishlistItem::VISIBILITY_FOLLOWERS;
        }

        if ($viewer && $viewer->isFriendsWith($owner->id)) {
            $allowed[] = EventWishlistItem::VISIBILITY_FRIENDS;
        }

        return $allowed;
    }

    public function upsertItem(User $user, Event $event, array $data): EventWishlistItem
    {
        if (! $event->isUpcoming()) {
            throw new InvalidArgumentException('Only upcoming events can be added to your wish list.');
        }

        $tier = strtolower((string) ($data['preferred_ticket_type'] ?? 'regular'));
        if (! in_array($tier, ['regular', 'vip', 'vvip'], true) || ! $event->isTierConfigured($tier)) {
            $tier = 'regular';
        }

        $desiredQty = max(1, min(5, (int) ($data['desired_quantity'] ?? 1)));
        $visibility = (string) ($data['visibility'] ?? EventWishlistItem::VISIBILITY_FOLLOWERS);
        if (! in_array($visibility, EventWishlistItem::VISIBILITIES, true)) {
            $visibility = EventWishlistItem::VISIBILITY_FOLLOWERS;
        }

        $occasionType = isset($data['occasion_type']) && in_array($data['occasion_type'], EventWishlistItem::OCCASIONS, true)
            ? $data['occasion_type']
            : null;
        $celebrationDate = ! empty($data['celebration_date']) ? $data['celebration_date'] : null;

        $item = EventWishlistItem::updateOrCreate(
            ['user_id' => $user->id, 'event_id' => $event->id],
            [
                'preferred_ticket_type' => $tier,
                'desired_quantity' => $desiredQty,
                'note' => isset($data['note']) ? trim((string) $data['note']) ?: null : null,
                'occasion_type' => $occasionType,
                'celebration_date' => $celebrationDate,
                'visibility' => $visibility,
                'status' => EventWishlistItem::STATUS_ACTIVE,
            ]
        );

        return $item->fresh(['user', 'event.organizer', 'event.media', 'fulfilledBy', 'pool.contributions']);
    }

    /**
     * Quote a surprise gift order of 1 or more events for $recipient.
     * Supports mixing wished-for events and any other upcoming events in the same checkout!
     *
     * @param  array<int,array{event_id:int,ticket_type?:string,quantity?:int,wishlist_item_id?:int|null}>  $lines
     */
    public function quoteGiftOrder(
        User $gifter,
        User $recipient,
        array $lines,
        ?string $currency = null,
        ?int $requestedTokens = null
    ): array {
        $this->assertCanGift($gifter, $recipient);

        $resolvedLines = $this->resolveGiftLines($gifter, $recipient, $lines);
        $baseCurrency = config('app.currency', 'UGX');
        $chargeCurrency = strtoupper((string) ($currency ?: $baseCurrency));
        $supported = config('monetization.supported_currencies', [$baseCurrency]);
        if (! in_array($chargeCurrency, $supported, true)) {
            $chargeCurrency = $baseCurrency;
        }

        $grossBase = 0.0;
        $baseTotal = 0.0;
        $serviceFee = 0.0;
        $totalBase = 0.0;
        $totalQuantity = 0;
        $estimatedPurchaseTokens = 0;
        $estimatedWishlistBonusTokens = 0;

        $purchasePercent = (float) config('rewards.earn.ticket_purchase.tokens_percent', 5);
        $purchaseMax = (int) config('rewards.earn.ticket_purchase.max_tokens', 25000);
        $wishlistBonusRule = RewardEngine::rule('wishlist_gift_fulfilled');
        $wishlistBonusPerItem = $wishlistBonusRule ? (int) $wishlistBonusRule->tokens : 0;

        $lineSummaries = [];

        foreach ($resolvedLines as $line) {
            /** @var Event $event */
            $event = $line['event'];
            $pricing = $line['pricing'];
            $wishlistItem = $line['wishlist_item'];

            $grossBase += (float) $pricing['gross_base_total'];
            $baseTotal += (float) $pricing['base_total'];
            $serviceFee += (float) $pricing['service_fee'];
            $totalBase += (float) $pricing['total_base'];
            $totalQuantity += (int) $pricing['total_quantity'];

            if ((float) $pricing['base_total'] > 0) {
                $estimatedPurchaseTokens += min(
                    (int) round((float) $pricing['base_total'] * $purchasePercent / 100),
                    $purchaseMax
                );

                if ($wishlistItem !== null && $wishlistBonusPerItem > 0) {
                    $estimatedWishlistBonusTokens += $wishlistBonusPerItem;
                }
            }

            $lineSummaries[] = [
                'event_id' => (int) $event->id,
                'event_name' => $event->event_name,
                'event_date' => optional($event->event_date)->toDateString(),
                'ticket_type' => $line['ticket_type'],
                'quantity' => $line['quantity'],
                'wishlist_item_id' => $wishlistItem?->id,
                'from_wishlist' => $wishlistItem !== null,
                'base_total' => (float) $pricing['base_total'],
                'service_fee' => (float) $pricing['service_fee'],
                'total_base' => (float) $pricing['total_base'],
                'wishlist_bonus_tokens' => ($wishlistItem !== null && (float) $pricing['base_total'] > 0)
                    ? $wishlistBonusPerItem
                    : 0,
            ];
        }

        $appliedTokens = RewardService::resolveApplicableTokens($gifter, $totalBase, $requestedTokens);
        $tokenDiscount = round($appliedTokens * (float) config('rewards.token_value', 1), 2);
        $chargeableBase = round(max(0.0, $totalBase - $tokenDiscount), 2);
        $fxQuote = $this->fx->quote($chargeableBase, $baseCurrency, $chargeCurrency);

        return [
            'recipient_id' => (int) $recipient->id,
            'items' => $lineSummaries,
            'total_quantity' => $totalQuantity,
            'gross_base_total' => round($grossBase, 2),
            'base_total' => round($baseTotal, 2),
            'service_fee' => round($serviceFee, 2),
            'tokens_applied' => $appliedTokens,
            'token_discount' => $tokenDiscount,
            'total_base' => $chargeableBase,
            'currency' => $chargeCurrency,
            'fx_rate' => $fxQuote['rate'],
            'total' => $fxQuote['converted'],
            'estimated_tokens_to_earn' => [
                'purchase_tokens' => $estimatedPurchaseTokens,
                'wishlist_bonus_tokens' => $estimatedWishlistBonusTokens,
                'total_tokens' => $estimatedPurchaseTokens + $estimatedWishlistBonusTokens,
            ],
            '_resolved' => $resolvedLines,
            '_fx' => $fxQuote,
            '_base_currency' => $baseCurrency,
        ];
    }

    /**
     * Initialize (or complete if free/100%-token) a surprise gift order of 1+ events.
     *
     * @return array{gift_order: TicketGiftOrder, payment_link: ?string}
     */
    public function initializeGiftOrder(User $gifter, User $recipient, array $payload, ?string $idempotencyKey = null): array
    {
        $idempotencyKey = $idempotencyKey !== null ? trim($idempotencyKey) : '';
        if ($idempotencyKey !== '') {
            $existing = TicketGiftOrder::where('gifter_id', $gifter->id)
                ->where('idempotency_key', $idempotencyKey)
                ->whereIn('status', ['pending', 'paid'])
                ->first();
            if ($existing) {
                return [
                    'gift_order' => $existing->fresh(['gifter', 'recipient', 'purchases.event', 'purchases.tickets.event']),
                    'payment_link' => null,
                ];
            }
        }

        $quote = $this->quoteGiftOrder(
            $gifter,
            $recipient,
            $payload['items'],
            $payload['currency'] ?? null,
            isset($payload['tokens_to_apply']) ? (int) $payload['tokens_to_apply'] : null
        );

        $resolvedLines = $quote['_resolved'];
        $fxQuote = $quote['_fx'];
        $baseCurrency = $quote['_base_currency'];
        $chargeCurrency = $quote['currency'];
        $chargeTotal = (float) $quote['total'];
        $appliedTokens = (int) $quote['tokens_applied'];
        $txRef = 'gift-'.$gifter->id.'-'.Str::random(10);
        $message = isset($payload['message']) ? trim((string) $payload['message']) ?: null : null;
        $isAnonymous = (bool) ($payload['is_anonymous'] ?? false);
        $revealAtCheckin = $isAnonymous && (bool) ($payload['reveal_at_checkin'] ?? false);

        $order = DB::transaction(function () use (
            $gifter,
            $recipient,
            $quote,
            $resolvedLines,
            $fxQuote,
            $baseCurrency,
            $chargeCurrency,
            $chargeTotal,
            $appliedTokens,
            $txRef,
            $message,
            $isAnonymous,
            $revealAtCheckin,
            $idempotencyKey,
            $payload
        ) {
            $order = TicketGiftOrder::create([
                'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                'gifter_id' => $gifter->id,
                'recipient_id' => $recipient->id,
                'message' => $message,
                'is_anonymous' => $isAnonymous,
                'reveal_at_checkin' => $revealAtCheckin,
                'base_total' => $quote['base_total'],
                'service_fee' => $quote['service_fee'],
                'total' => $chargeTotal,
                'currency' => $chargeCurrency,
                'payment_method' => $chargeTotal <= 0 ? 'free' : 'flutterwave',
                'external_id' => $txRef,
                'status' => 'pending',
                'tokens_applied' => $appliedTokens,
            ]);

            $firstPurchase = null;
            foreach ($resolvedLines as $idx => $line) {
                /** @var Event $event */
                $event = $line['event'];
                $pricing = $line['pricing'];
                /** @var ?EventWishlistItem $wishlistItem */
                $wishlistItem = $line['wishlist_item'];
                $lineTotal = $this->fx->quote((float) $pricing['total_base'], $baseCurrency, $chargeCurrency)['converted'];

                $purchaseData = [
                    // The recipient immediately owns the ticket once paid!
                    'user_id' => $recipient->id,
                    'gifted_by_user_id' => $gifter->id,
                    'gift_order_id' => $order->id,
                    'wishlist_item_id' => $wishlistItem?->id,
                    'gift_message' => $message,
                    'is_anonymous_gift' => $isAnonymous,
                    'event_id' => $event->id,
                    'ticket_type' => $line['ticket_type'],
                    'quantity' => $line['quantity'],
                    'base_total' => $pricing['base_total'],
                    'service_fee' => $pricing['service_fee'],
                    'total' => $lineTotal,
                    'currency' => $chargeCurrency,
                    'phone' => $payload['phone'] ?? $gifter->phone,
                    'payment_method' => $chargeTotal <= 0 ? 'free' : 'flutterwave',
                    'external_id' => $txRef.'-'.($idx + 1),
                    'status' => 'pending',
                ];

                foreach ([
                    'total_base' => (float) $pricing['total_base'],
                    'base_currency' => $baseCurrency,
                    'fx_rate' => $fxQuote['rate'],
                    'fx_source' => $fxQuote['provider'],
                    'fx_at' => $fxQuote['timestamp'],
                    'platform_fee_percent' => $pricing['platform_fee_percent'],
                    'ticket_breakdown' => $pricing['breakdown'],
                ] as $column => $value) {
                    if (Schema::hasColumn('ticket_purchases', $column)) {
                        $purchaseData[$column] = $value;
                    }
                }

                $purchase = TicketPurchase::create($purchaseData);
                $firstPurchase ??= $purchase;
            }

            if ($appliedTokens > 0 && $firstPurchase) {
                RewardService::redeemForPurchase($gifter, $firstPurchase, $appliedTokens);
            }

            return $order;
        });

        if ($chargeTotal <= 0) {
            $completed = $this->finalizePaidGiftOrder($order, 'FREE-GIFT-'.$order->id);

            return [
                'gift_order' => $completed,
                'payment_link' => null,
            ];
        }

        $eventCount = count($resolvedLines);
        $firstEventName = $resolvedLines[0]['event']->event_name;
        $desc = $eventCount === 1
            ? "Gift ticket for {$recipient->full_name}: {$firstEventName}"
            : "Gift bundle ({$eventCount} events) for {$recipient->full_name}";

        $payment = $this->flutterwave->initializePayment([
            'tx_ref' => $txRef,
            'amount' => $chargeTotal,
            'currency' => $chargeCurrency,
            'redirect_url' => route('flutterwave.callback'),
            'email' => $payload['email'] ?? $gifter->email,
            'phone' => $payload['phone'] ?? $gifter->phone,
            'name' => $payload['name'] ?? ($gifter->full_name ?: $gifter->username),
            'description' => $desc,
            'meta' => [
                'gift_order_id' => $order->id,
                'gifter_id' => $gifter->id,
                'recipient_id' => $recipient->id,
                'client' => 'mobile',
            ],
        ]);

        if (isset($payment['status']) && $payment['status'] === 'success') {
            return [
                'gift_order' => $order->fresh(['gifter', 'recipient', 'purchases.event', 'purchases.tickets.event']),
                'payment_link' => $payment['data']['link'],
            ];
        }

        $this->markGiftOrderFailed($order, 'Payment initialization failed');
        throw new RuntimeException('Failed to initialize gift payment. Please try again.');
    }

    /**
     * Verify a Flutterwave transaction for a multi-event gift order and fulfill atomically.
     */
    public function verifyAndCompleteGiftOrder(TicketGiftOrder $order, string $transactionId): array
    {
        if ($order->status === 'paid') {
            return [
                'status' => 'paid',
                'verified' => true,
                'message' => 'Gift order already confirmed.',
                'gift_order' => $order->fresh(['gifter', 'recipient', 'purchases.event', 'purchases.tickets.event']),
            ];
        }

        if ($order->status === 'failed') {
            return [
                'status' => 'failed',
                'verified' => false,
                'message' => 'Gift payment failed.',
                'gift_order' => $order,
            ];
        }

        $verification = $this->flutterwave->verifyTransaction($transactionId);
        if (! $verification || ($verification['status'] ?? null) !== 'success') {
            return [
                'status' => 'pending',
                'verified' => false,
                'message' => 'Unable to confirm gift payment with provider yet.',
                'gift_order' => $order,
            ];
        }

        $providerStatus = strtolower((string) ($verification['data']['status'] ?? ''));
        if ($providerStatus === 'failed' || $providerStatus === 'cancelled') {
            $this->markGiftOrderFailed($order, 'Provider reported payment '.$providerStatus);

            return [
                'status' => 'failed',
                'verified' => false,
                'message' => 'Gift payment '.$providerStatus.'.',
                'gift_order' => $order->fresh(),
            ];
        }

        if ($providerStatus !== 'successful') {
            return [
                'status' => 'pending',
                'verified' => false,
                'message' => 'Gift payment is still pending confirmation.',
                'gift_order' => $order,
            ];
        }

        $verifiedAmount = round((float) ($verification['data']['amount'] ?? 0), 2);
        $expectedAmount = round((float) $order->total, 2);
        $verifiedCurrency = strtoupper((string) ($verification['data']['currency'] ?? ''));
        $expectedCurrency = strtoupper((string) ($order->currency ?: config('app.currency', 'UGX')));
        $verifiedTxRef = (string) ($verification['data']['tx_ref'] ?? '');

        if (
            $verifiedTxRef !== $order->external_id
            || abs($verifiedAmount - $expectedAmount) > 0.01
            || $verifiedCurrency !== $expectedCurrency
        ) {
            $this->markGiftOrderFailed($order, 'Gift payment verification mismatch');

            return [
                'status' => 'failed',
                'verified' => false,
                'message' => 'Gift payment verification failed due to amount, currency, or reference mismatch.',
                'gift_order' => $order->fresh(),
            ];
        }

        $completed = $this->finalizePaidGiftOrder($order, $transactionId);

        return [
            'status' => 'paid',
            'verified' => true,
            'message' => 'Gift confirmed! Tickets have been delivered to your friend.',
            'gift_order' => $completed,
        ];
    }

    public function finalizePaidGiftOrder(TicketGiftOrder $order, ?string $flwRef = null): TicketGiftOrder
    {
        $purchases = $order->purchases()->get();
        $totalBonusTokens = 0;

        foreach ($purchases as $purchase) {
            $this->fulfillment->finalizePaid($purchase, $flwRef);
        }

        // Sum all tokens awarded to the gifter across the order's purchases (purchase + wishlist bonus).
        $purchaseIds = $purchases->pluck('id')->all();
        $totalAwarded = (int) \App\Models\RewardLedger::where('user_id', $order->gifter_id)
            ->where('type', 'earn')
            ->where(function ($q) use ($purchaseIds) {
                $q->where(function ($q2) use ($purchaseIds) {
                    $q2->where('source_type', TicketPurchase::class)->whereIn('source_id', $purchaseIds);
                });
            })
            ->sum('amount');

        DB::transaction(function () use ($order, $flwRef, $totalAwarded) {
            $locked = TicketGiftOrder::whereKey($order->id)->lockForUpdate()->first();
            if ($locked && $locked->status !== 'paid') {
                $locked->update([
                    'status' => 'paid',
                    'flw_ref' => $flwRef ?? $locked->flw_ref,
                    'paid_at' => $locked->paid_at ?? now(),
                    'tokens_awarded' => $totalAwarded,
                ]);
            }
        });

        $freshOrder = $order->fresh(['gifter', 'recipient', 'purchases.event', 'purchases.tickets.event']);
        $this->sendDirectGiftRevealMessages($freshOrder);

        return $freshOrder;
    }

    private function sendDirectGiftRevealMessages(?TicketGiftOrder $order): void
    {
        if (! $order || ! $order->gifter || ! $order->recipient) {
            return;
        }

        try {
            $gifterId = (int) $order->gifter_id;
            $recipientId = (int) $order->recipient_id;

            $conversation = \App\Models\Conversation::where('is_group', false)
                ->whereNull('match_id')
                ->whereHas('participants', fn ($q) => $q->where('user_id', $gifterId))
                ->whereHas('participants', fn ($q) => $q->where('user_id', $recipientId))
                ->first();

            if (! $conversation) {
                $conversation = \App\Models\Conversation::create(['is_group' => false]);
                \App\Models\ConversationParticipant::create(['conversation_id' => $conversation->id, 'user_id' => $gifterId]);
                \App\Models\ConversationParticipant::create(['conversation_id' => $conversation->id, 'user_id' => $recipientId]);
            }

            foreach ($order->purchases as $purchase) {
                if (! $purchase->event) {
                    continue;
                }
                $payload = [
                    'pool_id' => 0,
                    'gift_order_id' => (int) $order->id,
                    'event_id' => (int) $purchase->event_id,
                    'event_name' => $purchase->event->event_name,
                    'event_image' => $purchase->event->first_media_url,
                    'ticket_tier' => strtoupper((string) ($purchase->ticket_type ?: 'regular')),
                    'occasion' => $order->is_anonymous ? 'Secret Admirer Gift' : 'Surprise Gift',
                    'contributors_count' => 1,
                    'note' => $order->message ?: 'Surprised you with a ticket — see you there!',
                    'is_anonymous' => (bool) $order->is_anonymous,
                ];

                \App\Models\Message::create([
                    'conversation_id' => $conversation->id,
                    'sender_id' => $gifterId,
                    'event_id' => $purchase->event_id,
                    'type' => 'gift_reveal',
                    'body' => json_encode($payload),
                ]);
            }

            $conversation->touch();
        } catch (\Throwable) {
            // Non-blocking chat notification
        }
    }

    public function markGiftOrderFailed(TicketGiftOrder $order, string $reason): void
    {
        DB::transaction(function () use ($order) {
            $locked = TicketGiftOrder::whereKey($order->id)->lockForUpdate()->first();
            if ($locked && $locked->status === 'pending') {
                $locked->update(['status' => 'failed']);
            }
        });

        foreach ($order->purchases()->get() as $purchase) {
            $this->fulfillment->markFailed($purchase, $reason);
        }
    }

    /**
     * Hook called once by PaymentFulfillmentService::finalizePaid whenever ANY paid
     * TicketPurchase finishes — handles both single-event gifts and gift-bundle items.
     */
    public static function handlePaidGiftPurchase(TicketPurchase $purchase): int
    {
        if (! $purchase->isGift()) {
            return 0;
        }

        $gifter = User::find($purchase->gifted_by_user_id);
        $recipient = User::find($purchase->user_id);
        $event = $purchase->event;

        if (! $gifter || ! $recipient || (int) $gifter->id === (int) $recipient->id) {
            return 0;
        }

        // Resolve matching wish list item (explicitly passed OR auto-matched by recipient+event!).
        $wishlistItem = $purchase->wishlist_item_id
            ? EventWishlistItem::find($purchase->wishlist_item_id)
            : EventWishlistItem::where('user_id', $recipient->id)
                ->where('event_id', $purchase->event_id)
                ->first();

        if ($wishlistItem && ! $purchase->wishlist_item_id) {
            $purchase->forceFill(['wishlist_item_id' => $wishlistItem->id])->saveQuietly();
        }

        if ($wishlistItem) {
            $newFulfilled = (int) $wishlistItem->fulfilled_quantity + (int) $purchase->quantity;
            $wishlistItem->fulfilled_quantity = $newFulfilled;
            if ($newFulfilled >= max(1, (int) $wishlistItem->desired_quantity)) {
                $wishlistItem->status = EventWishlistItem::STATUS_FULFILLED;
                $wishlistItem->fulfilled_at = $wishlistItem->fulfilled_at ?? now();
                $wishlistItem->fulfilled_by_user_id = $gifter->id;
            }
            $wishlistItem->save();
        }

        // Award wishlist-gifting bonus tokens + reputation to the gifter via RewardEngine!
        $bonusTokens = RewardEngine::evaluateWishlistGift($gifter, $purchase, $wishlistItem);

        // Notify the recipient of their surprise gift ticket!
        if ($event) {
            $senderLabel = $purchase->is_anonymous_gift
                ? 'A secret admirer'
                : ($gifter->full_name ?: '@'.$gifter->username);

            $body = "{$senderLabel} surprised you with {$purchase->quantity} ".strtoupper((string) $purchase->ticket_type)." ticket(s) for {$event->event_name}!";
            if ($purchase->gift_message) {
                $body .= ' "'.mb_substr($purchase->gift_message, 0, 140).'"';
            }

            Notification::record(
                'ticket_gift_received',
                $recipient,
                'Surprise Ticket Gift!',
                $body,
                $purchase,
                $purchase->is_anonymous_gift ? null : $gifter,
                [
                    'purchase_id' => (int) $purchase->id,
                    'event_id' => (int) $event->id,
                    'event_name' => $event->event_name,
                    'quantity' => (int) $purchase->quantity,
                    'is_anonymous' => (bool) $purchase->is_anonymous_gift,
                ],
                'success'
            );

            // Notify the gifter if they earned wishlist-gifting bonus tokens!
            if ($bonusTokens > 0) {
                Notification::record(
                    'wishlist_gift_reward',
                    $gifter,
                    'Wish List Gift Bonus Earned!',
                    "You earned +{$bonusTokens} reward tokens for fulfilling {$recipient->full_name}'s wish list for {$event->event_name}!",
                    $purchase,
                    $recipient,
                    [
                        'purchase_id' => (int) $purchase->id,
                        'event_id' => (int) $event->id,
                        'tokens' => $bonusTokens,
                    ],
                    'success'
                );
            }
        }

        return $bonusTokens;
    }

    /**
     * Upcoming wish list items from people $viewer follows (and mutual friends).
     */
    public function friendsFeed(User $viewer, int $perPage = 20)
    {
        $followingIds = $viewer->following()->pluck('following_id')->all();
        if (empty($followingIds)) {
            return EventWishlistItem::whereRaw('1 = 0')->paginate($perPage);
        }

        $friendIds = $viewer->friendIds();
        $blockedIds = array_unique(array_merge(
            $viewer->blockedUsers()->pluck('users.id')->all(),
            $viewer->blockedByUsers()->pluck('users.id')->all()
        ));

        return EventWishlistItem::query()
            ->whereIn('user_id', $followingIds)
            ->when(! empty($blockedIds), fn ($q) => $q->whereNotIn('user_id', $blockedIds))
            ->whereHas('event', fn ($q) => $q->upcoming())
            ->where(function ($q) use ($friendIds) {
                $q->whereIn('visibility', [
                    EventWishlistItem::VISIBILITY_PUBLIC,
                    EventWishlistItem::VISIBILITY_FOLLOWERS,
                ]);
                if (! empty($friendIds)) {
                    $q->orWhere(function ($q2) use ($friendIds) {
                        $q2->where('visibility', EventWishlistItem::VISIBILITY_FRIENDS)
                            ->whereIn('user_id', $friendIds);
                    });
                }
            })
            ->with(['user', 'event.organizer', 'event.media', 'fulfilledBy', 'pool.contributions'])
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->latest()
            ->paginate($perPage);
    }

    private function assertCanGift(User $gifter, User $recipient): void
    {
        if ((int) $gifter->id === (int) $recipient->id) {
            throw new InvalidArgumentException('You cannot gift a ticket to yourself — use regular checkout instead.');
        }

        if ($gifter->hasBlocked($recipient->id) || $recipient->hasBlocked($gifter->id)) {
            throw new InvalidArgumentException('You cannot send a gift ticket to this user.');
        }
    }

    /**
     * Validate every gift line item, checking ticket tier availability and optional wish list linkage.
     */
    private function resolveGiftLines(User $gifter, User $recipient, array $lines): array
    {
        if (empty($lines)) {
            throw new InvalidArgumentException('Select at least one event ticket to gift.');
        }

        if (count($lines) > 10) {
            throw new InvalidArgumentException('You can gift up to 10 events in a single surprise order.');
        }

        $resolved = [];
        $seenEventIds = [];

        foreach ($lines as $raw) {
            $eventId = (int) ($raw['event_id'] ?? 0);
            if ($eventId <= 0) {
                throw new InvalidArgumentException('Each gift item must specify a valid event.');
            }
            if (in_array($eventId, $seenEventIds, true)) {
                throw new InvalidArgumentException('Each event can only appear once in a gift order; increase quantity instead.');
            }
            $seenEventIds[] = $eventId;

            $event = Event::find($eventId);
            if (! $event) {
                throw new InvalidArgumentException('One of the selected events could not be found.');
            }

            if (! $event->isUpcoming()) {
                throw new InvalidArgumentException("Ticket sales for {$event->event_name} have closed.");
            }

            if ($event->isSoldOut()) {
                throw new InvalidArgumentException("{$event->event_name} is sold out.");
            }

            $wishlistItem = null;
            if (! empty($raw['wishlist_item_id'])) {
                $wishlistItem = EventWishlistItem::where('id', (int) $raw['wishlist_item_id'])
                    ->where('user_id', $recipient->id)
                    ->where('event_id', $event->id)
                    ->first();
            } else {
                // Auto-match if this event happens to be on the recipient's visible wish list!
                $candidate = EventWishlistItem::where('user_id', $recipient->id)
                    ->where('event_id', $event->id)
                    ->first();
                if ($candidate && self::canViewItem($candidate, $gifter)) {
                    $wishlistItem = $candidate;
                }
            }

            $tier = strtolower((string) ($raw['ticket_type'] ?? $wishlistItem?->preferred_ticket_type ?? 'regular'));
            if (! in_array($tier, ['regular', 'vip', 'vvip'], true) || ! $event->isTierConfigured($tier)) {
                throw new InvalidArgumentException(strtoupper($tier)." tickets are not available for {$event->event_name}.");
            }

            $qty = max(1, min(10, (int) ($raw['quantity'] ?? $wishlistItem?->remainingQuantity() ?: 1)));
            $remaining = $event->remainingTicketsForTier($tier);
            if ($remaining !== null && $qty > $remaining) {
                throw new InvalidArgumentException(
                    $remaining === 0
                        ? strtoupper($tier)." tickets for {$event->event_name} are sold out."
                        : "Only {$remaining} ".strtoupper($tier)." ticket(s) remaining for {$event->event_name}."
                );
            }

            $pricing = EventCheckoutPricing::computeForSelections($event, [$tier => $qty], null);

            $resolved[] = [
                'event' => $event,
                'ticket_type' => $tier,
                'quantity' => $qty,
                'wishlist_item' => $wishlistItem,
                'pricing' => $pricing,
            ];
        }

        return $resolved;
    }
}
