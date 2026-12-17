<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\TicketResource;
use App\Models\Event;
use App\Models\EventSquadDrop;
use App\Models\EventWishlistItem;
use App\Models\TicketGiftOrder;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Services\EventCheckoutPricing;
use App\Services\FlutterwaveService;
use App\Services\FxService;
use App\Services\Marketing\AttributionService;
use App\Services\PaymentFulfillmentService;
use App\Services\RewardService;
use App\Services\WishlistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Mobile payment gateway.
 *
 * Sensitive payment processing stays on the Laravel server. The React Native app
 * only receives a checkout link (or an order id); it never gains access to the
 * Flutterwave secret key and can never mark a payment as "successful" itself.
 *
 * Payment verification and ticket issuance are centralized in PaymentFulfillmentService,
 * shared by the web callback, mobile verify endpoint, and signed Flutterwave webhook.
 */
class PaymentController extends ApiController
{
    protected FlutterwaveService $flutterwave;

    protected PaymentFulfillmentService $fulfillment;

    public function __construct(FlutterwaveService $flutterwave, PaymentFulfillmentService $fulfillment)
    {
        $this->flutterwave = $flutterwave;
        $this->fulfillment = $fulfillment;
    }

    /**
     * GET /api/v1/payments/quote?event_id=&tickets=&promo_code=&currency=&tokens_to_apply=
     */
    public function quote(Request $request, FxService $fx): JsonResponse
    {
        $validated = $request->validate([
            'event_id' => 'required|integer|exists:events,id',
            'ticket_type' => 'nullable|in:regular,vip,vvip',
            'quantity' => 'nullable|integer|min:1',
            'tickets' => 'nullable',
            'promo_code' => 'nullable|string|max:80',
            'currency' => 'nullable|string|max:5',
            'tokens_to_apply' => 'nullable|integer|min:0',
        ]);

        $event = Event::findOrFail($validated['event_id']);
        $baseCurrency = config('app.currency', 'UGX');
        $chargeCurrency = strtoupper((string) ($validated['currency'] ?? $baseCurrency));
        $supported = config('monetization.supported_currencies', [$baseCurrency]);
        if (! in_array($chargeCurrency, $supported, true)) {
            $chargeCurrency = $baseCurrency;
        }

        $selections = $this->ticketSelections($request);
        if (empty($selections)) {
            return $this->unprocessable('Please select at least one ticket.');
        }

        if ($error = $this->validateAvailability($event, $selections)) {
            return $this->unprocessable($error);
        }

        $pricing = EventCheckoutPricing::computeForSelections($event, $selections, $validated['promo_code'] ?? null);

        $requestedTokens = isset($validated['tokens_to_apply']) ? (int) $validated['tokens_to_apply'] : null;
        $appliedTokens = $request->user()
            ? RewardService::resolveApplicableTokens($request->user(), (float) $pricing['total_base'], $requestedTokens)
            : 0;
        $tokenDiscount = round($appliedTokens * (float) config('rewards.token_value', 1), 2);
        $chargeableBase = round(max(0.0, (float) $pricing['total_base'] - $tokenDiscount), 2);

        $fxQuote = $fx->quote((float) $chargeableBase, $baseCurrency, $chargeCurrency);
        $rate = (float) ($fxQuote['rate'] ?: 1.0);
        $convertLine = static function (float $baseAmount) use ($baseCurrency, $chargeCurrency, $rate): float {
            if ($chargeCurrency === $baseCurrency) {
                return round($baseAmount, 2);
            }
            $zeroDecimal = in_array($chargeCurrency, ['UGX', 'RWF', 'TZS', 'XOF', 'XAF', 'JPY'], true);

            return round($baseAmount * $rate, $zeroDecimal ? 0 : 2);
        };

        return $this->ok('Price quote generated.', [
            'quote' => [
                'base_currency' => $baseCurrency,
                'base_total' => (float) $pricing['base_total'],
                'service_fee' => (float) $pricing['service_fee'],
                'total_base' => (float) $chargeableBase,
                'gross_base_total' => (float) $pricing['gross_base_total'],
                'discount_amount' => (float) $pricing['discount_amount'],
                'tokens_applied' => (int) $appliedTokens,
                'token_discount' => (float) $tokenDiscount,
                'display_gross_total' => $convertLine((float) $pricing['gross_base_total']),
                'display_discount_amount' => $convertLine((float) $pricing['discount_amount']),
                'display_service_fee' => $convertLine((float) $pricing['service_fee']),
                'display_token_discount' => $convertLine((float) $tokenDiscount),
                'total_quantity' => (int) $pricing['total_quantity'],
                'primary_ticket_type' => $pricing['primary_ticket_type'],
                'breakdown' => $pricing['breakdown'],
                'promo_applied' => (bool) $pricing['promo_code_id'],
                'currency' => $chargeCurrency,
                'fx_rate' => $fxQuote['rate'],
                'fx_provider' => $fxQuote['provider'],
                'total' => $fxQuote['converted'],
            ],
        ]);
    }

    /**
     * POST /api/v1/payments/initialize  (JSON)
     */
    public function initialize(Request $request, FxService $fx): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'event_id' => 'required|integer|exists:events,id',
            'email' => 'required|email',
            'name' => 'required|string|max:255',
            'ticket_type' => 'nullable|in:regular,vip,vvip',
            'quantity' => 'nullable|integer|min:1',
            'tickets' => 'nullable',
            'promo_code' => 'nullable|string|max:80',
            'currency' => 'nullable|string|max:5',
            'phone' => 'nullable|string|max:30',
            'tokens_to_apply' => 'nullable|integer|min:0',
            'idempotency_key' => 'nullable|string|max:80',
            'gift_recipient_id' => 'nullable|integer|exists:users,id',
            'wishlist_item_id' => 'nullable|integer|exists:event_wishlist_items,id',
            'gift_message' => 'nullable|string|max:500',
            'is_anonymous_gift' => 'nullable|boolean',
            'referral_code' => 'nullable|string|max:32',
            'attribution_id' => 'nullable|integer|exists:creator_attributions,id',
            'source_type' => 'nullable|string|max:32',
            'source_id' => 'nullable|integer',
            'squad_code' => 'nullable|string|max:24',
        ]);

        $giftRecipient = null;
        $wishlistItem = null;
        if (! empty($validated['gift_recipient_id'])) {
            $giftRecipient = User::findOrFail((int) $validated['gift_recipient_id']);
            if ((int) $giftRecipient->id === (int) $user->id) {
                return $this->unprocessable('You cannot gift a ticket to yourself.');
            }
            if ($user->hasBlocked($giftRecipient->id) || $giftRecipient->hasBlocked($user->id)) {
                return $this->unprocessable('You cannot gift tickets to this user.');
            }
            if (! empty($validated['wishlist_item_id'])) {
                $wishlistItem = EventWishlistItem::where('id', (int) $validated['wishlist_item_id'])
                    ->where('user_id', $giftRecipient->id)
                    ->where('event_id', (int) $validated['event_id'])
                    ->first();
            }
        }

        $event = Event::findOrFail($validated['event_id']);
        $selections = $this->ticketSelections($request);

        if (empty($selections)) {
            return $this->unprocessable('Please select at least one ticket.');
        }

        if ($error = $this->validateAvailability($event, $selections)) {
            return $this->unprocessable($error);
        }

        $pricing = EventCheckoutPricing::computeForSelections($event, $selections, $validated['promo_code'] ?? null);

        if (($validated['promo_code'] ?? null) && ! $pricing['promo_code_id']) {
            return $this->unprocessable('Invalid or expired promo code.');
        }

        $baseCurrency = config('app.currency', 'UGX');
        $chargeCurrency = strtoupper((string) ($validated['currency'] ?? $baseCurrency));
        $supported = config('monetization.supported_currencies', [$baseCurrency]);
        if (! in_array($chargeCurrency, $supported, true)) {
            $chargeCurrency = $baseCurrency;
        }

        // Phase 4 — apply reward tokens (capped server-side at the configured
        // share of total_base and by the user's balance). The charged amounts
        // below reflect the discount; the token part itself is tracked in
        // reward_ledger / reward_redemptions (never on the client).
        $requestedTokens = isset($validated['tokens_to_apply']) ? (int) $validated['tokens_to_apply'] : null;
        $appliedTokens = RewardService::resolveApplicableTokens($user, (float) $pricing['total_base'], $requestedTokens);
        $tokenDiscount = round($appliedTokens * (float) config('rewards.token_value', 1), 2);
        $chargeableBase = round(max(0.0, (float) $pricing['total_base'] - $tokenDiscount), 2);

        $totalBase = $chargeableBase;
        $fxQuote = $fx->quote((float) $totalBase, $baseCurrency, $chargeCurrency);
        $chargeTotal = $fxQuote['converted'];

        // Optional idempotency guard: if the same key already created a pending/paid
        // purchase for this user & event, reuse it instead of double-charging/double-issuing.
        $idempotencyKey = trim((string) ($request->header('Idempotency-Key') ?: ($validated['idempotency_key'] ?? '')));
        $txRef = $idempotencyKey !== ''
            ? 'fly-'.$event->id.'-'.substr(hash('sha256', $user->id.':'.$idempotencyKey), 0, 16)
            : 'fly-'.$event->id.'-'.Str::random(10);

        if ($idempotencyKey !== '') {
            $existing = TicketPurchase::where('user_id', $user->id)
                ->where('event_id', $event->id)
                ->where('external_id', $txRef)
                ->whereIn('status', ['pending', 'paid'])
                ->first();

            if ($existing && $existing->status === 'paid') {
                $existing->load(['tickets.event']);

                return $this->ok('Order already completed.', [
                    'purchase' => [
                        'id' => $existing->id,
                        'tx_ref' => $existing->external_id,
                        'amount' => (float) $existing->total,
                        'currency' => $existing->currency,
                        'status' => 'paid',
                    ],
                    'payment_link' => null,
                    'tickets' => TicketResource::many($existing->tickets->all()),
                ], 200);
            }
        }

        $squadDrop = null;
        if (! $giftRecipient && ! empty($validated['squad_code'])) {
            $squadDrop = EventSquadDrop::where('code', strtoupper(trim((string) $validated['squad_code'])))
                ->where('event_id', $event->id)
                ->first();
            if ($squadDrop && $squadDrop->isExpired()) {
                $squadDrop = null;
            }
        }

        $effectiveRefCode = $validated['referral_code'] ?? null;
        $effectiveSourceType = $validated['source_type'] ?? null;
        $effectiveSourceId = isset($validated['source_id']) ? (int) $validated['source_id'] : null;

        if (! $effectiveRefCode && $squadDrop && (int) $squadDrop->leader_user_id !== (int) $user->id) {
            $leader = User::find($squadDrop->leader_user_id);
            if ($leader) {
                $effectiveRefCode = $leader->ensureReferralCode();
                $effectiveSourceType = $effectiveSourceType ?: 'squad';
                $effectiveSourceId = $effectiveSourceId ?: (int) $squadDrop->id;
            }
        }

        $resolvedAttribution = app(AttributionService::class)->resolveForCheckout(
            $event,
            $user,
            $effectiveRefCode,
            isset($validated['attribution_id']) ? (int) $validated['attribution_id'] : null,
            $effectiveSourceType,
            $effectiveSourceId,
            $validated['phone'] ?? null
        );

        $purchaseData = [
            'user_id' => $giftRecipient ? $giftRecipient->id : $user->id,
            'gifted_by_user_id' => $giftRecipient ? $user->id : null,
            'wishlist_item_id' => $wishlistItem?->id,
            'referred_by_user_id' => $resolvedAttribution ? $resolvedAttribution['promoter']->id : null,
            'attribution_id' => $resolvedAttribution && $resolvedAttribution['attribution'] ? $resolvedAttribution['attribution']->id : null,
            'squad_drop_id' => $squadDrop?->id,
            'gift_message' => $giftRecipient && isset($validated['gift_message']) ? trim((string) $validated['gift_message']) ?: null : null,
            'is_anonymous_gift' => $giftRecipient ? (bool) ($validated['is_anonymous_gift'] ?? false) : false,
            'event_id' => $event->id,
            'ticket_type' => $pricing['primary_ticket_type'],
            'quantity' => $pricing['total_quantity'],
            'base_total' => $pricing['base_total'],
            'service_fee' => $pricing['service_fee'],
            'total' => $chargeTotal,
            'currency' => $chargeCurrency,
            'phone' => $validated['phone'] ?? null,
            'payment_method' => $chargeTotal <= 0 ? 'free' : 'flutterwave',
            'external_id' => $txRef,
            'status' => 'pending',
        ];

        foreach ([
            'total_base' => $totalBase,
            'base_currency' => $baseCurrency,
            'fx_rate' => $fxQuote['rate'],
            'fx_source' => $fxQuote['provider'],
            'fx_at' => $fxQuote['timestamp'],
            'promo_code_id' => $pricing['promo_code_id'] ?? null,
            'promo_redeemed' => false,
            'platform_fee_percent' => $pricing['platform_fee_percent'],
            'ticket_breakdown' => $pricing['breakdown'],
        ] as $column => $value) {
            if (Schema::hasColumn('ticket_purchases', $column)) {
                $purchaseData[$column] = $value;
            }
        }

        // Lock the Event row while re-checking capacity (including recent 15-min
        // pending holds) and creating the purchase + token spend atomically so
        // concurrent checkouts can never oversell a tier.
        try {
            $purchase = DB::transaction(function () use ($event, $selections, $purchaseData, $user, $appliedTokens) {
                $lockedEvent = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
                if ($error = $this->validateAvailability($lockedEvent, $selections, true)) {
                    throw new RuntimeException($error);
                }

                $purchase = TicketPurchase::create($purchaseData);
                RewardService::redeemForPurchase($user, $purchase, $appliedTokens);

                return $purchase;
            });
        } catch (RuntimeException $e) {
            return $this->unprocessable($e->getMessage());
        }

        // Free events or 100%-discounted checkouts never need an external payment link.
        if ($chargeTotal <= 0) {
            $completed = $this->fulfillment->completeFreePurchase($purchase);

            return $this->ok('Tickets issued.', [
                'purchase' => [
                    'id' => $completed->id,
                    'tx_ref' => $txRef,
                    'amount' => 0.0,
                    'currency' => $chargeCurrency,
                    'status' => 'paid',
                ],
                'payment_link' => null,
                'tickets' => TicketResource::many($completed->tickets->all()),
            ], 201);
        }

        $paymentData = [
            'tx_ref' => $txRef,
            'amount' => $chargeTotal,
            'currency' => $chargeCurrency,
            'redirect_url' => route('flutterwave.callback'),
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'name' => $validated['name'],
            'description' => "Payment for {$event->event_name} tickets",
            'meta' => [
                'purchase_id' => $purchase->id,
                'event_id' => $event->id,
                'user_id' => $user->id,
                'client' => 'mobile',
            ],
        ];

        $payment = $this->flutterwave->initializePayment($paymentData);

        if (isset($payment['status']) && $payment['status'] === 'success') {
            return $this->ok('Payment initialized.', [
                'purchase' => [
                    'id' => $purchase->id,
                    'tx_ref' => $txRef,
                    'amount' => $chargeTotal,
                    'currency' => $chargeCurrency,
                    'status' => 'pending',
                ],
                'payment_link' => $payment['data']['link'],
            ], 201);
        }

        $this->fulfillment->markFailed($purchase, 'Payment initialization failed');

        return response()->json([
            'success' => false,
            'message' => 'Failed to initialize payment. Please try again.',
            'errors' => [],
        ], 500);
    }

    /**
     * GET /api/v1/payments/{purchase}
     */
    public function status(Request $request, TicketPurchase $purchase): JsonResponse
    {
        $this->abortUnless($purchase->payerUserId() === (int) $request->user()->id, 'You may only view your own payments.');

        $purchase->loadMissing('tickets.event');

        return $this->ok('Payment status retrieved.', [
            'purchase' => [
                'id' => $purchase->id,
                'event_id' => $purchase->event_id,
                'ticket_type' => $purchase->ticket_type,
                'quantity' => (int) $purchase->quantity,
                'total' => (float) $purchase->total,
                'currency' => $purchase->currency,
                'status' => $purchase->status,
                'payment_method' => $purchase->payment_method,
                'tx_ref' => $purchase->external_id,
                'paid_at' => optional($purchase->paid_at)->toIso8601String(),
                'tickets' => $purchase->status === 'paid'
                    ? TicketResource::many($purchase->tickets->all())
                    : [],
            ],
        ]);
    }

    /**
     * POST /api/v1/payments/{purchase}/verify
     * Ask Flutterwave via Laravel whether this payment truly succeeded, and if so,
     * atomically finalize the purchase, redeem promos/rewards, and issue tickets.
     */
    public function verify(Request $request, TicketPurchase $purchase): JsonResponse
    {
        $this->abortUnless($purchase->payerUserId() === (int) $request->user()->id, 'You may only verify your own payments.');

        if ($purchase->status === 'paid') {
            $this->fulfillment->ensureTicketsGenerated($purchase);
            $purchase->load('tickets.event');

            return $this->ok('Payment already verified.', [
                'status' => 'paid',
                'provider_verified' => true,
                'tickets' => TicketResource::many($purchase->tickets->all()),
            ]);
        }

        if ($purchase->status === 'failed') {
            return $this->ok('Payment failed.', [
                'status' => 'failed',
                'provider_verified' => false,
            ]);
        }

        $validated = $request->validate(['transaction_id' => 'required|string|max:64']);
        $result = $this->fulfillment->verifyAndComplete($purchase, $validated['transaction_id']);

        $payload = [
            'status' => $result['status'],
            'provider_verified' => $result['verified'],
        ];

        if ($result['status'] === 'paid') {
            $payload['tickets'] = TicketResource::many($result['purchase']->tickets->all());
        }

        return $this->ok($result['message'], $payload);
    }

    /**
     * POST /api/v1/webhooks/flutterwave
     * Signed server-to-server webhook for reliable mobile & web fulfillment even when
     * the user closes the browser before the redirect completes.
     */
    public function webhook(Request $request): JsonResponse
    {
        $secret = (string) config('services.flutterwave.webhook_secret', '');
        $signature = (string) $request->header('verif-hash', '');

        if ($secret === '' || $signature === '' || ! hash_equals($secret, $signature)) {
            Log::warning('Rejected Flutterwave webhook with invalid signature');

            return response()->json(['success' => false, 'message' => 'Invalid signature.'], 401);
        }

        $data = $request->input('data', []);
        $txRef = (string) ($data['tx_ref'] ?? '');
        $transactionId = (string) ($data['id'] ?? '');

        if ($txRef === '' || $transactionId === '') {
            return $this->ok('Ignored webhook payload.');
        }

        $purchase = TicketPurchase::where('external_id', $txRef)->first();
        if (! $purchase) {
            $giftOrder = TicketGiftOrder::where('external_id', $txRef)->first();
            if ($giftOrder) {
                $result = app(WishlistService::class)->verifyAndCompleteGiftOrder($giftOrder, $transactionId);

                return $this->ok('Gift webhook processed.', ['status' => $result['status']]);
            }

            $contribution = \App\Models\WishlistPoolContribution::where('payment_reference', $txRef)->first();
            if ($contribution) {
                $result = app(\App\Services\EngagementEcosystemService::class)->verifyAndCompletePoolContribution($contribution, $transactionId);

                return $this->ok('Pool contribution webhook processed.', ['status' => $result['status']]);
            }

            return $this->ok('Purchase not found for tx_ref.');
        }

        $result = $this->fulfillment->verifyAndComplete($purchase, $transactionId);

        return $this->ok('Webhook processed.', ['status' => $result['status']]);
    }

    private function validateAvailability(Event $event, array $selections, bool $includePendingHolds = false): ?string
    {
        if (! $event->isUpcoming()) {
            return 'Ticket sales are closed because this event has already ended.';
        }

        if ($event->isSoldOut()) {
            return 'This event is sold out.';
        }

        foreach ($selections as $type => $qty) {
            if (! $event->isTierConfigured($type)) {
                return strtoupper($type).' tickets are not available for this event.';
            }

            $remaining = $event->remainingTicketsForTier($type, $includePendingHolds);
            if ($remaining !== null && $qty > $remaining) {
                return $remaining === 0
                    ? strtoupper($type).' tickets are sold out.'
                    : "Only {$remaining} ".strtoupper($type).' ticket(s) remaining.';
            }
        }

        return null;
    }

    private function ticketSelections(Request $request): array
    {
        $allowed = ['regular', 'vip', 'vvip'];
        $selections = [];

        $tickets = $request->input('tickets');
        if (is_string($tickets)) {
            $decoded = json_decode($tickets, true);
            $tickets = is_array($decoded) ? $decoded : null;
        }

        if ($tickets === null && $request->filled('ticket_type') && (int) $request->input('quantity') > 0) {
            $tickets = [$request->input('ticket_type') => (int) $request->input('quantity')];
        }

        if (is_array($tickets)) {
            foreach ($tickets as $type => $qty) {
                $type = strtolower((string) $type);
                $qty = (int) $qty;
                if (in_array($type, $allowed, true) && $qty > 0) {
                    $selections[$type] = $qty;
                }
            }
        }

        return $selections;
    }

    private function unprocessable(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [],
        ], 422);
    }
}