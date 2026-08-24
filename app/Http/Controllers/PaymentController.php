<?php

namespace App\Http\Controllers;

use App\Models\Event; // ✅ CORRECT
use App\Models\PromoCode;
use App\Services\EventCheckoutPricing;
use App\Services\FxService;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    /**
     * Show payment page for selected event, ticket type, and quantity
     */
    public function paymentPage(Request $request, Event $event, FxService $fx)
    {
        $ticketSelections = $this->ticketSelectionsFromRequest($request);

        // Validate inputs
        if (empty($ticketSelections)) {
            return redirect()->back()->with('error', 'Please select at least one ticket.');
        }

        $promoInput = (string) $request->query('promo_code', '');
        $quote = EventCheckoutPricing::computeForSelections($event, $ticketSelections, $promoInput);
        // Invalid client-supplied promo: treat as warning on page instead of silent ignore
        $promoError = PromoCode::normalizedCode($promoInput) && ! $quote['promo']
            ? 'That promo code is not valid or has expired.'
            : null;

        $baseTotal = $quote['base_total'];
        $serviceFee = $quote['service_fee'];
        $totalBase = $quote['total_base'];
        $grossBaseTotal = $quote['gross_base_total'];
        $discountAmount = $quote['discount_amount'];
        $ticketBreakdown = $quote['breakdown'];
        $quantity = $quote['total_quantity'];
        $ticketType = $quote['primary_ticket_type'];
        $ticketPayload = json_encode($ticketSelections);

        $baseCurrency = config('app.currency', 'UGX');
        $supportedCurrencies = config('monetization.supported_currencies', [$baseCurrency]);
        $currency = strtoupper($request->query('currency', $baseCurrency));
        if (!in_array($currency, $supportedCurrencies, true)) {
            $currency = $baseCurrency;
        }

        $fxQuote = $fx->quote((float) $totalBase, $baseCurrency, $currency);
        $total = $fxQuote['converted'];
        $fxRate = $fxQuote['rate'];
        $fxProvider = $fxQuote['provider'];

        return view('payment.index', compact(
            'event',
            'ticketType',
            'quantity',
            'promoInput',
            'promoError',
            'baseTotal',
            'grossBaseTotal',
            'discountAmount',
            'serviceFee',
            'total',
            'totalBase',
            'baseCurrency',
            'currency',
            'fxRate',
            'fxProvider',
            'supportedCurrencies',
            'ticketBreakdown',
            'ticketPayload'
        ));
    }

    public function fxQuote(Request $request, FxService $fx)
    {
        $request->validate([
            'amount' => 'required|numeric|min:0',
            'from' => 'required|string|max:5',
            'to' => 'required|string|max:5',
        ]);

        $quote = $fx->quote((float) $request->amount, $request->from, $request->to);

        return response()->json([
            'rate' => $quote['rate'],
            'converted' => $quote['converted'],
            'provider' => $quote['provider'],
            'timestamp' => $quote['timestamp']->toDateTimeString(),
        ]);
    }

    /**
     * Handles form submission and redirects to the checkout page.
     */
    public function processPayment(Request $request)
    {
        $request->validate([
            'event_id' => 'required|exists:events,id',
            'ticket_type' => 'nullable|in:regular,vip,vvip',
            'quantity' => 'nullable|integer|min:1',
            'tickets' => 'nullable',
            'currency' => 'nullable|string|max:5',
            'promo_code' => 'nullable|string|max:80',
        ]);

        $event = Event::findOrFail($request->event_id);

        $params = array_filter([
            'event' => $event,
            'ticket_type' => $request->ticket_type,
            'quantity' => $request->quantity,
            'tickets' => $request->tickets,
            'currency' => strtoupper((string) $request->currency),
            'promo_code' => $request->promo_code,
        ], fn ($value) => filled($value));

        return redirect()->route('payment.page', $params);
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
