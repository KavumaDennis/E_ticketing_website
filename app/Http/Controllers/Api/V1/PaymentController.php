<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\Event;
use App\Models\TicketPurchase;
use App\Services\EventCheckoutPricing;
use App\Services\FlutterwaveService;
use App\Services\FxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Mobile payment gateway.
 *
 * Sensitive payment processing stays on the Laravel server. The React Native app
 * only receives a checkout link (or an order id); it never gains access to the
 * Flutterwave secret key and can never mark a payment as "successful" itself.
 *
 * The Flutterwave callback/webhook route defined in web.php remains the place
 * where Laravel independently verifies the payment with the provider and
 * finalizes ticket generation.
 */
class PaymentController extends ApiController
{
    protected FlutterwaveService $flutterwave;

    public function __construct(FlutterwaveService $flutterwave)
    {
        $this->flutterwave = $flutterwave;
    }

    /**
     * GET /api/v1/payments/quote?event_id=&tickets=&promo_code=&currency=
     */
    public function quote(Request $request, FxService $fx): JsonResponse
    {
        $validated = $request->validate([
            'event_id' => 'required|integer|exists:events,id',
            'ticket_type' => 'nullable|in:regular,vip,vvip',
            'quantity' => 'nullable|integer|min:1',
            'tickets' => 'nullable|array',
            'promo_code' => 'nullable|string|max:80',
            'currency' => 'nullable|string|max:5',
        ]);

        $event = Event::findOrFail($validated['event_id']);
        $baseCurrency = config('app.currency', 'UGX');
        $chargeCurrency = strtoupper((string) ($validated['currency'] ?? $baseCurrency));

        $selections = $this->ticketSelections($request);
        if (empty($selections)) {
            return response()->json([
                'success' => false,
                'message' => 'Please select at least one ticket.',
                'errors' => [],
            ], 422);
        }

        $pricing = EventCheckoutPricing::computeForSelections($event, $selections, $validated['promo_code'] ?? null);

        $fxQuote = $fx->quote((float) $pricing['total_base'], $baseCurrency, $chargeCurrency);

        return $this->ok('Price quote generated.', [
            'quote' => [
                'base_total' => (float) $pricing['base_total'],
                'service_fee' => (float) $pricing['service_fee'],
                'total_base' => (float) $pricing['total_base'],
                'gross_base_total' => (float) $pricing['gross_base_total'],
                'discount_amount' => (float) $pricing['discount_amount'],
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
            'tickets' => 'nullable|array',
            'promo_code' => 'nullable|string|max:80',
            'currency' => 'nullable|string|max:5',
            'phone' => 'nullable|string|max:30',
        ]);

        $event = Event::findOrFail($validated['event_id']);
        $selections = $this->ticketSelections($request);

        if (empty($selections)) {
            return response()->json([
                'success' => false,
                'message' => 'Please select at least one ticket.',
                'errors' => [],
            ], 422);
        }

        $pricing = EventCheckoutPricing::computeForSelections($event, $selections, $validated['promo_code'] ?? null);

        if (($validated['promo_code'] ?? null) && ! $pricing['promo_code_id']) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired promo code.',
                'errors' => [],
            ], 422);
        }

        $baseCurrency = config('app.currency', 'UGX');
        $chargeCurrency = strtoupper((string) ($validated['currency'] ?? $baseCurrency));
        $supported = config('monetization.supported_currencies', [$baseCurrency]);
        if (! in_array($chargeCurrency, $supported, true)) {
            $chargeCurrency = $baseCurrency;
        }

        $totalBase = $pricing['total_base'];
        $fxQuote = $fx->quote((float) $totalBase, $baseCurrency, $chargeCurrency);
        $chargeTotal = $fxQuote['converted'];

        $txRef = 'fly-'.$event->id.'-'.Str::random(10);

        $purchaseData = [
            'user_id' => $user->id,
            'event_id' => $event->id,
            'ticket_type' => $pricing['primary_ticket_type'],
            'quantity' => $pricing['total_quantity'],
            'base_total' => $pricing['base_total'],
            'service_fee' => $pricing['service_fee'],
            'total' => $chargeTotal,
            'currency' => $chargeCurrency,
            'phone' => $validated['phone'] ?? null,
            'payment_method' => 'flutterwave',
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

        $purchase = TicketPurchase::create($purchaseData);

        $paymentData = [
            'tx_ref' => $txRef,
            'amount' => $chargeTotal,
            'currency' => $chargeCurrency,
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'name' => $validated['name'],
            'description' => "Payment for {$event->event_name} tickets",
            'meta' => [
                'purchase_id' => $purchase->id,
                'event_id' => $event->id,
                'user_id' => $user->id,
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

        $purchase->update(['status' => 'failed']);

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
        $this->abortUnless((int) $purchase->user_id === (int) $request->user()->id, 'You may only view your own payments.');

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
            ],
        ]);
    }

    /**
     * POST /api/v1/payments/{purchase}/verify
     * Ask the provider, via Laravel, whether this payment truly succeeded.
     */
    public function verify(Request $request, TicketPurchase $purchase): JsonResponse
    {
        $this->abortUnless((int) $purchase->user_id === (int) $request->user()->id, 'You may only verify your own payments.');

        if ($purchase->status === 'paid') {
            return $this->ok('Payment already verified.', ['status' => 'paid']);
        }

        if ($purchase->status === 'failed') {
            return $this->ok('Payment failed.', ['status' => 'failed']);
        }

        $validated = $request->validate(['transaction_id' => 'required|string|max:64']);
        $verification = $this->flutterwave->verifyTransaction($validated['transaction_id']);

        $verified = $verification
            && ($verification['status'] ?? null) === 'success'
            && ($verification['data']['status'] ?? null) === 'successful';

        return $this->ok('Verification check completed.', [
            'status' => $verified ? 'confirmed' : 'pending',
            'provider_verified' => (bool) $verified,
        ]);
    }

    private function ticketSelections(Request $request): array
    {
        $allowed = ['regular', 'vip', 'vvip'];
        $selections = [];

        $tickets = $request->input('tickets');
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
}