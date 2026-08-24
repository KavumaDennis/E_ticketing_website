<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\PromoCode;
use App\Models\TicketPurchase;
use App\Models\Ticket;
use App\Services\EventCheckoutPricing;
use App\Services\FlutterwaveService;
use App\Services\FxService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Encoding\Encoding;

class FlutterwaveController extends Controller
{
    protected $flutterwave;

    public function __construct(FlutterwaveService $flutterwave)
    {
        $this->flutterwave = $flutterwave;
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
        $status = $request->status;
        $txRef = $request->tx_ref;
        $transactionId = $request->transaction_id;

        if ($status === 'successful' || $status === 'completed') {
            $verification = $this->flutterwave->verifyTransaction($transactionId);

            if ($verification && isset($verification['status']) && $verification['status'] === 'success' && $verification['data']['status'] === 'successful') {
                $purchase = TicketPurchase::where('external_id', $txRef)->first();

                if ($purchase) {
                    $verifiedAmount = round((float) ($verification['data']['amount'] ?? 0), 2);
                    $expectedAmount = round((float) $purchase->total, 2);
                    $verifiedCurrency = strtoupper((string) ($verification['data']['currency'] ?? ''));
                    $expectedCurrency = strtoupper((string) $purchase->currency);
                    $verifiedTxRef = (string) ($verification['data']['tx_ref'] ?? '');

                    if ($verifiedTxRef !== $purchase->external_id || $verifiedAmount !== $expectedAmount || $verifiedCurrency !== $expectedCurrency) {
                        Log::warning('Flutterwave verification mismatch', [
                            'purchase_id' => $purchase->id,
                            'expected_tx_ref' => $purchase->external_id,
                            'verified_tx_ref' => $verifiedTxRef,
                            'expected_amount' => $expectedAmount,
                            'verified_amount' => $verifiedAmount,
                            'expected_currency' => $expectedCurrency,
                            'verified_currency' => $verifiedCurrency,
                        ]);

                        $purchase->update(['status' => 'failed']);
                        return redirect()->route('payment.page', [
                            'event' => $purchase->event_id,
                            'ticket_type' => $purchase->ticket_type,
                            'quantity' => $purchase->quantity,
                        ])->with('error', 'Payment verification failed. Please contact support if you were charged.');
                    }

                    if ($purchase->status !== 'paid') {
                        $purchase->update([
                            'status'  => 'paid',
                            'flw_ref' => $transactionId,
                            'paid_at' => now(),
                        ]);

                        PromoCode::redeemForPaidPurchase($purchase);
                        $this->generateTickets($purchase);
                    }

                    return redirect()
                        ->route('ticket.view', $purchase->id)
                        ->with('success', 'Payment successful!')
                        ->with('prompt_join_group_event_id', $purchase->event_id);
                }
            }
        }

        if ($txRef) {
            TicketPurchase::where('external_id', $txRef)
                ->where('status', 'pending')
                ->update(['status' => 'failed']);
        }

        return redirect()->route('home')->with('error', 'Payment failed or was cancelled.');
    }

    protected function generateTickets($purchase)
    {
        $qrFolder = public_path('storage/qrcodes');
        if (!file_exists($qrFolder)) {
            mkdir($qrFolder, 0777, true);
        }

        $breakdown = $purchase->ticket_breakdown ?: [
            $purchase->ticket_type => ['quantity' => $purchase->quantity],
        ];

        foreach ($breakdown as $type => $line) {
            $quantity = is_array($line) ? (int) ($line['quantity'] ?? 0) : (int) $line;
            for ($i = 0; $i < $quantity; $i++) {
                $ticketCode = strtoupper(Str::random(12));
                $ticket = Ticket::create([
                    'ticket_purchase_id' => $purchase->id,
                    'event_id'           => $purchase->event_id,
                    'ticket_code'        => $ticketCode,
                    'ticket_type'        => $type,
                    'quantity'           => 1,
                ]);

                $qrPath = "{$qrFolder}/{$ticketCode}.png";
                $qrCode = QrCode::create($ticketCode)
                    ->setSize(300)
                    ->setMargin(10)
                    ->setEncoding(new Encoding('UTF-8'));

                (new PngWriter())
                    ->write($qrCode)
                    ->saveToFile($qrPath);

                $ticket->update(['qr_code_path' => "storage/qrcodes/{$ticketCode}.png"]);
            }
        }

        // Notify User
        \App\Models\Notification::create([
            'user_id' => $purchase->user_id,
            'title' => 'Tickets Confirmed!',
            'message' => "Your payment for {$purchase->event->event_name} was successful. Your tickets are ready!",
            'type' => 'success',
            'related_id' => $purchase->id,
            'related_type' => TicketPurchase::class,
            'action_url' => route('ticket.view', $purchase),
        ]);

        // Notify Organizer
        \App\Models\Notification::create([
            'user_id' => $purchase->event->organizer->user_id,
            'title' => 'Ticket Sale!',
            'message' => "Someone just purchased {$purchase->quantity} ticket(s) for your event: {$purchase->event->event_name}.",
            'type' => 'success',
            'related_id' => $purchase->event_id,
            'related_type' => Event::class,
            'action_url' => route('event.show', $purchase->event_id),
        ]);

        \App\Jobs\SendTicketNotifications::dispatchSync($purchase);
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
