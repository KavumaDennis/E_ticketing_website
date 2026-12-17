<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Services\FlutterwaveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class BoostController extends Controller
{
    protected $flutterwave;

    public function __construct(FlutterwaveService $flutterwave)
    {
        $this->flutterwave = $flutterwave;
    }

    public function selectPlan(Event $event)
    {
        if (! $event->organizer || (int) $event->organizer->user_id !== (int) auth()->id()) {
            abort(403);
        }

        $plans = collect(config('monetization.boosting', []))
            ->only(['24_hours', '7_days', '30_days'])
            ->toArray();

        return view('dashboard.boost.select-plan', compact('event', 'plans'));
    }

    public function initialize(Request $request, Event $event)
    {
        $request->validate([
            'plan' => 'required|in:24_hours,7_days,30_days',
            'payment_method' => 'required|in:flutterwave',
        ]);

        if (! $event->organizer || (int) $event->organizer->user_id !== (int) auth()->id()) {
            abort(403);
        }

        $plans = collect(config('monetization.boosting', []))
            ->only(['24_hours', '7_days', '30_days'])
            ->toArray();
        $amount = $plans[$request->plan] ?? null;
        if ($amount === null) {
            return back()->with('error', 'Invalid boost plan selected.');
        }

        $txRef = 'boost-'.$event->id.'-'.$request->plan.'-'.Str::random(10);

        $paymentData = [
            'tx_ref' => $txRef,
            'amount' => $amount,
            'currency' => 'UGX',
            'redirect_url' => route('boost.callback'),
            'email' => auth()->user()->email,
            'phone' => auth()->user()->phone,
            'name' => auth()->user()->first_name.' '.auth()->user()->last_name,
            'description' => 'Boosting event: '.$event->event_name.' ('.$request->plan.')',
        ];

        $payment = $this->flutterwave->initializePayment($paymentData);

        if (isset($payment['status']) && $payment['status'] === 'success') {
            return redirect($payment['data']['link']);
        }

        return back()->with('error', 'Flutterwave initialization failed.');
    }

    public function callback(Request $request)
    {
        $status = strtolower((string) $request->query('status', ''));
        $txRef = (string) $request->query('tx_ref', '');
        $transactionId = (string) $request->query('transaction_id', '');

        if (($status === 'successful' || $status === 'completed') && $transactionId !== '' && $txRef !== '') {
            $verification = $this->flutterwave->verifyTransaction($transactionId);

            if (
                $verification
                && ($verification['status'] ?? null) === 'success'
                && strtolower((string) ($verification['data']['status'] ?? '')) === 'successful'
            ) {
                $verifiedTxRef = (string) ($verification['data']['tx_ref'] ?? '');
                $verifiedAmount = round((float) ($verification['data']['amount'] ?? 0), 2);
                $verifiedCurrency = strtoupper((string) ($verification['data']['currency'] ?? ''));

                if ($verifiedTxRef !== $txRef || $verifiedCurrency !== 'UGX') {
                    return redirect()->route('user.dashboard.overview')->with('error', 'Boost payment verification mismatch.');
                }

                $parts = explode('-', $verifiedTxRef);
                if (count($parts) < 3 || $parts[0] !== 'boost') {
                    return redirect()->route('user.dashboard.overview')->with('error', 'Invalid boost reference.');
                }

                $event = Event::with('organizer')->find($parts[1]);
                $plan = $parts[2];
                $plans = collect(config('monetization.boosting', []))
                    ->only(['24_hours', '7_days', '30_days'])
                    ->toArray();
                $expectedAmount = isset($plans[$plan]) ? round((float) $plans[$plan], 2) : null;

                if (
                    ! $event
                    || $expectedAmount === null
                    || $verifiedAmount < $expectedAmount
                    || (int) $event->organizer?->user_id !== (int) auth()->id()
                ) {
                    return redirect()->route('user.dashboard.overview')->with('error', 'Boost payment could not be verified.');
                }

                if (! Cache::add('flw_boost_tx:'.$transactionId, true, now()->addDays(90))) {
                    return redirect()->route('user.dashboard.overview')->with('error', 'This boost transaction has already been applied.');
                }

                $this->applyBoost($verifiedTxRef);

                return redirect()->route('user.dashboard.overview')->with('success', 'Event boosted successfully!');
            }
        }

        return redirect()->route('user.dashboard.overview')->with('error', 'Boost payment failed.');
    }

    protected function applyBoost($txRef)
    {
        $parts = explode('-', $txRef);
        if (count($parts) >= 3 && $parts[0] === 'boost') {
            $eventId = $parts[1];
            $plan = $parts[2];

            $event = Event::find($eventId);
            if ($event) {
                $days = 0;
                if ($plan === '24_hours') {
                    $days = 1;
                } elseif ($plan === '7_days') {
                    $days = 7;
                } elseif ($plan === '30_days') {
                    $days = 30;
                }

                if ($days > 0) {
                    $event->update([
                        'is_boosted' => true,
                        'boosted_until' => now()->addDays($days),
                    ]);
                }
            }
        }
    }
}
