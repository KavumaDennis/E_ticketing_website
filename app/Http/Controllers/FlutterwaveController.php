<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\PromoCode;
use App\Models\TicketGiftOrder;
use App\Models\TicketPurchase;
use App\Models\WishlistPoolContribution;
use App\Services\EngagementEcosystemService;
use App\Services\EventCheckoutPricing;
use App\Services\FlutterwaveService;
use App\Services\FxService;
use App\Services\PaymentFulfillmentService;
use App\Services\WishlistService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Schema;

class FlutterwaveController extends Controller
{
    protected $flutterwave;

    protected PaymentFulfillmentService $fulfillment;

    public function __construct(FlutterwaveService $flutterwave, PaymentFulfillmentService $fulfillment)
    {
        $this->flutterwave = $flutterwave;
        $this->fulfillment = $fulfillment;
    }

    public function initialize(Request $request, FxService $fx)
    {
        $request->validate([
            'event_id' => 'required|integer',
            'ticket_type' => 'nullable|in:regular,vip,vvip',
            'quantity' => 'nullable|integer|min:1',
            'tickets' => 'nullable',
            'total' => 'nullable|numeric|min:0',
            'promo_code' => 'nullable|string|max:80',
            'currency' => 'nullable|string|max:5',
            'email' => 'required|email',
            'phone' => 'nullable|string',
            'name' => 'required|string',
        ]);

        $event = Event::findOrFail($request->event_id);
        $txRef = 'fly-' . $event->id . '-' . Str::random(10);

        $ticketSelections = $this->ticketSelectionsFromRequest($request);
        if (empty($ticketSelections)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Please select at least one ticket.',
            ], 422);
        }

        if (! $event->isUpcoming()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Ticket sales are closed because this event has already ended.',
            ], 422);
        }

        if ($event->isSoldOut()) {
            return response()->json([
                'status' => 'error',
                'message' => 'This event is sold out.',
            ], 422);
        }

        foreach ($ticketSelections as $type => $qty) {
            if (! $event->isTierConfigured($type)) {
                return response()->json([
                    'status' => 'error',
                    'message' => strtoupper($type).' tickets are not available for this event.',
                ], 422);
            }

            $remaining = $event->remainingTicketsForTier($type);
            if ($remaining !== null && $qty > $remaining) {
                return response()->json([
                    'status' => 'error',
                    'message' => $remaining === 0
                        ? strtoupper($type).' tickets are sold out.'
                        : "Only {$remaining} ".strtoupper($type).' ticket(s) remaining.',
                ], 422);
            }
        }

        $pricing = EventCheckoutPricing::computeForSelections($event, $ticketSelections, $request->input('promo_code'));
        $ticketType = $pricing['primary_ticket_type'];
        $quantity = $pricing['total_quantity'];
        $desiredPromo = PromoCode::normalizedCode($request->input('promo_code'));
        if ($desiredPromo && ! $pricing['promo_code_id']) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid or expired promo code.',
            ], 422);
        }

        $calcBaseTotal = $pricing['base_total'];
        $serviceFee = $pricing['service_fee'];

        $baseCurrency = config('app.currency', 'UGX');
        $supportedCurrencies = config('monetization.supported_currencies', [$baseCurrency]);
        $chargeCurrency = strtoupper($request->input('currency', $baseCurrency));
        if (!in_array($chargeCurrency, $supportedCurrencies, true)) {
            $chargeCurrency = $baseCurrency;
        }

        $totalBase = $pricing['total_base'];
        $fxQuote = $fx->quote((float) $totalBase, $baseCurrency, $chargeCurrency);
        $chargeTotal = $fxQuote['converted'];

        $purchaseData = [
            'user_id'        => auth()->id(),
            'event_id'       => $event->id,
            'ticket_type'    => $ticketType,
            'quantity'       => $quantity,
            'base_total'     => $calcBaseTotal,
            'service_fee'    => $serviceFee,
            'total'          => $chargeTotal,
            'currency'       => $chargeCurrency,
            'phone'          => $request->phone,
            'payment_method' => 'flutterwave',
            'external_id'    => $txRef, // tx_ref
            'status'         => 'pending',
        ];

        if (Schema::hasColumn('ticket_purchases', 'total_base')) {
            $purchaseData['total_base'] = $totalBase;
        }
        if (Schema::hasColumn('ticket_purchases', 'base_currency')) {
            $purchaseData['base_currency'] = $baseCurrency;
        }
        if (Schema::hasColumn('ticket_purchases', 'fx_rate')) {
            $purchaseData['fx_rate'] = $fxQuote['rate'];
        }
        if (Schema::hasColumn('ticket_purchases', 'fx_source')) {
            $purchaseData['fx_source'] = $fxQuote['provider'];
        }
        if (Schema::hasColumn('ticket_purchases', 'fx_at')) {
            $purchaseData['fx_at'] = $fxQuote['timestamp'];
        }

        if (Schema::hasColumn('ticket_purchases', 'promo_code_id')) {
            $purchaseData['promo_code_id'] = $pricing['promo_code_id'];
            $purchaseData['promo_redeemed'] = false;
        }
        if (Schema::hasColumn('ticket_purchases', 'platform_fee_percent')) {
            $pct = $pricing['platform_fee_percent'];
            $purchaseData['platform_fee_percent'] = $pct === null ? null : round((float) $pct, 4);
        }
        if (Schema::hasColumn('ticket_purchases', 'ticket_breakdown')) {
            $purchaseData['ticket_breakdown'] = $pricing['breakdown'];
        }

        $purchase = TicketPurchase::create($purchaseData);

        $paymentData = [
            'tx_ref'       => $txRef,
            'amount'       => $chargeTotal,
            'currency'     => $chargeCurrency,
            'redirect_url' => route('flutterwave.callback'),
            'email'        => $request->email,
            'phone'        => $request->phone,
            'name'         => $request->name,
            'description'  => "Payment for " . $event->event_name . " tickets",
            'meta' => [
                'purchase_id' => $purchase->id,
                'event_id' => $event->id,
                'user_id' => auth()->id(),
            ],
        ];

        $payment = $this->flutterwave->initializePayment($paymentData);

        if (isset($payment['status']) && $payment['status'] === 'success') {
            return response()->json([
                'status' => 'success',
                'link'   => $payment['data']['link'],
            ]);
        }

        return response()->json([
            'status' => 'error',
            'message' => 'Failed to initialize payment with Flutterwave',
        ], 500);
    }

    public function callback(Request $request)
    {
        $status = strtolower((string) $request->query('status', ''));
        $txRef = (string) $request->query('tx_ref', '');
        $transactionId = (string) $request->query('transaction_id', '');

        $purchase = $txRef !== '' ? TicketPurchase::where('external_id', $txRef)->first() : null;

        // Handle Wishlist Gift Orders (tx_ref = gift-...)
        if (! $purchase && $txRef !== '' && str_starts_with($txRef, 'gift-')) {
            $giftOrder = TicketGiftOrder::where('external_id', $txRef)->first();
            if ($giftOrder) {
                $wishlistService = app(WishlistService::class);
                if (($status === 'successful' || $status === 'completed') && $transactionId !== '') {
                    $result = $wishlistService->verifyAndCompleteGiftOrder($giftOrder, $transactionId);
                    if ($result['status'] === 'paid') {
                        $deepLink = 'akavaako://gift-complete?gift_order_id='.$giftOrder->id.'&status=paid&transaction_id='.urlencode($transactionId);

                        return response(
                            '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                            .'<title>Gift Sent — Akavaako</title></head>'
                            .'<body style="background:#05140C;color:#F9FAFB;font-family:system-ui,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px;text-align:center">'
                            .'<div style="max-width:380px"><h1 style="color:#05df72">Surprise Gift Delivered!</h1>'
                            .'<p style="color:#CBD5E1">Your payment succeeded and the gift tickets have been sent to your friend. You can close this window and return to Akavaako.</p>'
                            .'<a href="'.e($deepLink).'" style="display:inline-block;margin-top:16px;padding:12px 20px;border-radius:999px;background:#FF8904;color:#05140C;font-weight:700;text-decoration:none">Return to Akavaako</a>'
                            .'</div></body></html>',
                            200,
                            ['Content-Type' => 'text/html; charset=UTF-8']
                        );
                    }
                }

                if ($giftOrder->status === 'pending') {
                    $wishlistService->markGiftOrderFailed($giftOrder, 'Gift payment failed or cancelled');
                }

                return response(
                    '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                    .'<title>Gift Payment Cancelled — Akavaako</title></head>'
                    .'<body style="background:#05140C;color:#F9FAFB;font-family:system-ui,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px;text-align:center">'
                    .'<div style="max-width:380px"><h1 style="color:#FF8904">Gift Payment Not Completed</h1>'
                    .'<p style="color:#CBD5E1">Your gift payment was cancelled or could not be verified. You can close this window and try again in Akavaako.</p>'
                    .'</div></body></html>',
                    200,
                    ['Content-Type' => 'text/html; charset=UTF-8']
                );
            }
        }

        // Handle Wishlist Pool Chip-In Contributions (tx_ref = CHIP-...)
        if (! $purchase && $txRef !== '' && str_starts_with($txRef, 'CHIP-')) {
            $contribution = WishlistPoolContribution::where('payment_reference', $txRef)->first();
            if ($contribution) {
                $ecosystem = app(EngagementEcosystemService::class);
                if (($status === 'successful' || $status === 'completed') && $transactionId !== '') {
                    $result = $ecosystem->verifyAndCompletePoolContribution($contribution, $transactionId);
                    if ($result['status'] === 'completed') {
                        $deepLink = 'akavaako://pool-complete?pool_id='.$contribution->pool_id.'&status=completed';

                        return response(
                            '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                            .'<title>Chip-In Confirmed — Akavaako</title></head>'
                            .'<body style="background:#05140C;color:#F9FAFB;font-family:system-ui,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px;text-align:center">'
                            .'<div style="max-width:380px"><h1 style="color:#05df72">Chip-In Received!</h1>'
                            .'<p style="color:#CBD5E1">Thank you for chipping in! Your contribution has been added to the wish list pool.</p>'
                            .'<a href="'.e($deepLink).'" style="display:inline-block;margin-top:16px;padding:12px 20px;border-radius:999px;background:#FF8904;color:#05140C;font-weight:700;text-decoration:none">Return to Akavaako</a>'
                            .'</div></body></html>',
                            200,
                            ['Content-Type' => 'text/html; charset=UTF-8']
                        );
                    }
                }

                if ($contribution->status === WishlistPoolContribution::STATUS_PENDING) {
                    $ecosystem->markPoolContributionFailed($contribution);
                }

                return response(
                    '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                    .'<title>Chip-In Cancelled — Akavaako</title></head>'
                    .'<body style="background:#05140C;color:#F9FAFB;font-family:system-ui,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px;text-align:center">'
                    .'<div style="max-width:380px"><h1 style="color:#FF8904">Chip-In Not Completed</h1>'
                    .'<p style="color:#CBD5E1">Your contribution was cancelled or could not be verified. You can close this window and try again.</p>'
                    .'</div></body></html>',
                    200,
                    ['Content-Type' => 'text/html; charset=UTF-8']
                );
            }
        }

        if (($status === 'successful' || $status === 'completed') && $purchase && $transactionId !== '') {
            $result = $this->fulfillment->verifyAndComplete($purchase, $transactionId);

            if ($result['status'] === 'paid') {
                if (auth()->check() && (int) auth()->id() === (int) $purchase->user_id) {
                    return redirect()
                        ->route('ticket.view', $purchase->id)
                        ->with('success', 'Payment successful!')
                        ->with('prompt_join_group_event_id', $purchase->event_id);
                }

                // Mobile browser handoff (no Laravel web session cookie): return a
                // clean confirmation page that also offers a return deep link to the app.
                $deepLink = 'akavaako://payment-complete?purchase_id='.$purchase->id.'&status=paid&transaction_id='.urlencode($transactionId);

                return response(
                    '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                    .'<title>Payment Confirmed — Akavaako</title></head>'
                    .'<body style="background:#05140C;color:#F9FAFB;font-family:system-ui,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px;text-align:center">'
                    .'<div style="max-width:380px"><h1 style="color:#05df72">Tickets Confirmed</h1>'
                    .'<p style="color:#CBD5E1">Your payment succeeded and your tickets have been issued. You can close this window and return to Akavaako.</p>'
                    .'<a href="'.e($deepLink).'" style="display:inline-block;margin-top:16px;padding:12px 20px;border-radius:999px;background:#FF8904;color:#05140C;font-weight:700;text-decoration:none">Return to Akavaako</a>'
                    .'</div></body></html>',
                    200,
                    ['Content-Type' => 'text/html; charset=UTF-8']
                );
            }

            if (auth()->check()) {
                return redirect()->route('payment.page', [
                    'event' => $purchase->event_id,
                    'ticket_type' => $purchase->ticket_type,
                    'quantity' => $purchase->quantity,
                ])->with('error', 'Payment verification failed. Please contact support if you were charged.');
            }
        }

        if ($purchase && $purchase->status === 'pending') {
            $this->fulfillment->markFailed($purchase, 'Payment failed or cancelled');
        }

        if (auth()->check()) {
            return redirect()->route('home')->with('error', 'Payment failed or was cancelled.');
        }

        return response(
            '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>Payment Cancelled — Akavaako</title></head>'
            .'<body style="background:#05140C;color:#F9FAFB;font-family:system-ui,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px;text-align:center">'
            .'<div style="max-width:380px"><h1 style="color:#FF8904">Payment Not Completed</h1>'
            .'<p style="color:#CBD5E1">Your payment was cancelled or could not be verified. You can close this window and try again in Akavaako.</p>'
            .'</div></body></html>',
            200,
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    }

    private function ticketSelectionsFromRequest(Request $request): array
    {
        $allowed = ['regular', 'vip', 'vvip'];
        $selections = [];
        $tickets = $request->input('tickets');

        if (is_string($tickets)) {
            $decoded = json_decode($tickets, true);
            $tickets = is_array($decoded) ? $decoded : [];
        }

        if (is_array($tickets)) {
            foreach ($tickets as $type => $quantity) {
                $type = strtolower((string) $type);
                $quantity = (int) $quantity;
                if (in_array($type, $allowed, true) && $quantity > 0) {
                    $selections[$type] = $quantity;
                }
            }
        }

        if (empty($selections)) {
            $ticketType = strtolower((string) $request->ticket_type);
            $quantity = (int) $request->quantity;
            if (in_array($ticketType, $allowed, true) && $quantity > 0) {
                $selections[$ticketType] = $quantity;
            }
        }

        return $selections;
    }
}
