<?php

namespace App\Services;

use App\Jobs\SendTicketNotifications;
use App\Models\Event;
use App\Models\Notification;
use App\Models\PromoCode;
use App\Models\Ticket;
use App\Models\TicketPurchase;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Single authoritative payment verification and ticket fulfillment service.
 *
 * Shared by web Flutterwave callbacks, mobile POST /api/v1/payments/{purchase}/verify,
 * signed Flutterwave webhooks, and zero-cost (free / 100%-discounted) checkouts.
 *
 * Guarantees:
 * - Always verifies provider status, tx_ref, amount, and currency before marking paid.
 * - Acquires a row lock (lockForUpdate) inside DB::transaction so concurrent callbacks
 *   and webhooks can never issue duplicate tickets or double-redeem promos/rewards.
 * - Reverses redeemed reward tokens whenever a verification mismatch or failure occurs.
 */
class PaymentFulfillmentService
{
    public function __construct(
        private readonly FlutterwaveService $flutterwave
    ) {
    }

    /**
     * Verify a Flutterwave transaction id against a specific purchase and finalize it atomically.
     *
     * @return array{
     *   status: 'paid'|'failed'|'pending',
     *   verified: bool,
     *   message: string,
     *   purchase: TicketPurchase
     * }
     */
    public function verifyAndComplete(TicketPurchase $purchase, string $transactionId): array
    {
        if ($purchase->status === 'paid') {
            $this->ensureTicketsGenerated($purchase);

            return [
                'status' => 'paid',
                'verified' => true,
                'message' => 'Payment already verified.',
                'purchase' => $purchase->fresh(['tickets', 'event']),
            ];
        }

        if ($purchase->status === 'failed') {
            return [
                'status' => 'failed',
                'verified' => false,
                'message' => 'Payment failed.',
                'purchase' => $purchase,
            ];
        }

        $verification = $this->flutterwave->verifyTransaction($transactionId);

        if (! $verification || ($verification['status'] ?? null) !== 'success') {
            return [
                'status' => 'pending',
                'verified' => false,
                'message' => 'Unable to confirm payment with provider yet.',
                'purchase' => $purchase,
            ];
        }

        $providerStatus = strtolower((string) ($verification['data']['status'] ?? ''));

        if ($providerStatus === 'failed' || $providerStatus === 'cancelled') {
            $this->markFailed($purchase, 'Provider reported payment '.$providerStatus);

            return [
                'status' => 'failed',
                'verified' => false,
                'message' => 'Payment '.$providerStatus.'.',
                'purchase' => $purchase->fresh(),
            ];
        }

        if ($providerStatus !== 'successful') {
            return [
                'status' => 'pending',
                'verified' => false,
                'message' => 'Payment is still pending confirmation.',
                'purchase' => $purchase,
            ];
        }

        $verifiedAmount = round((float) ($verification['data']['amount'] ?? 0), 2);
        $expectedAmount = round((float) $purchase->total, 2);
        $verifiedCurrency = strtoupper((string) ($verification['data']['currency'] ?? ''));
        $expectedCurrency = strtoupper((string) ($purchase->currency ?: config('app.currency', 'UGX')));
        $verifiedTxRef = (string) ($verification['data']['tx_ref'] ?? '');

        if (
            ($purchase->external_id && $verifiedTxRef !== $purchase->external_id)
            || abs($verifiedAmount - $expectedAmount) > 0.01
            || $verifiedCurrency !== $expectedCurrency
        ) {
            Log::warning('Flutterwave verification mismatch', [
                'purchase_id' => $purchase->id,
                'transaction_id' => $transactionId,
                'expected_tx_ref' => $purchase->external_id,
                'verified_tx_ref' => $verifiedTxRef,
                'expected_amount' => $expectedAmount,
                'verified_amount' => $verifiedAmount,
                'expected_currency' => $expectedCurrency,
                'verified_currency' => $verifiedCurrency,
            ]);

            $this->markFailed($purchase, 'Payment verification mismatch');

            return [
                'status' => 'failed',
                'verified' => false,
                'message' => 'Payment verification failed due to amount, currency, or reference mismatch.',
                'purchase' => $purchase->fresh(),
            ];
        }

        $completed = $this->finalizePaid($purchase, $transactionId);

        return [
            'status' => 'paid',
            'verified' => true,
            'message' => 'Payment verified and tickets issued.',
            'purchase' => $completed,
        ];
    }

    /**
     * Immediately finalize a zero-amount (free event or 100%-discounted) purchase.
     */
    public function completeFreePurchase(TicketPurchase $purchase): TicketPurchase
    {
        return $this->finalizePaid($purchase, 'FREE-'.$purchase->id);
    }

    /**
     * Mark a pending purchase as failed and reverse any redeemed tokens atomically.
     */
    public function markFailed(TicketPurchase $purchase, string $reason = 'Payment failed or cancelled'): void
    {
        $reversed = DB::transaction(function () use ($purchase) {
            $locked = TicketPurchase::whereKey($purchase->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'pending') {
                return false;
            }

            $locked->update(['status' => 'failed']);

            return true;
        });

        if ($reversed) {
            RewardService::reverseForPurchase($purchase, $reason);
        }
    }

    /**
     * Transition a purchase to paid and generate its tickets exactly once under a DB row lock.
     */
    public function finalizePaid(TicketPurchase $purchase, ?string $flwRef = null): TicketPurchase
    {
        $justFinalized = false;

        $finalized = DB::transaction(function () use ($purchase, $flwRef, &$justFinalized) {
            /** @var TicketPurchase $locked */
            $locked = TicketPurchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'paid') {
                $locked->update([
                    'status' => 'paid',
                    'flw_ref' => $flwRef ?? $locked->flw_ref,
                    'paid_at' => $locked->paid_at ?? now(),
                ]);

                PromoCode::redeemForPaidPurchase($locked);
                RewardService::earnForPaidPurchase($locked);
                if ($locked->isGift()) {
                    WishlistService::handlePaidGiftPurchase($locked);
                }
                if ($locked->referred_by_user_id) {
                    app(\App\Services\Marketing\AttributionService::class)->handlePaidAttributedPurchase($locked);
                }
                if ($locked->squad_drop_id) {
                    app(\App\Services\Marketing\SquadDropService::class)->handlePaidSquadPurchase($locked);
                }
                $justFinalized = true;
            }

            $this->generateTicketsLocked($locked);

            return $locked;
        });

        if ($justFinalized) {
            $this->dispatchPostPurchaseNotifications($finalized);
        }

        return $finalized->fresh(['tickets', 'event']);
    }

    /**
     * Idempotent guard ensuring a paid purchase has its tickets generated.
     */
    public function ensureTicketsGenerated(TicketPurchase $purchase): void
    {
        DB::transaction(function () use ($purchase) {
            $locked = TicketPurchase::whereKey($purchase->id)->lockForUpdate()->first();
            if ($locked && $locked->status === 'paid') {
                $this->generateTicketsLocked($locked);
            }
        });
    }

    private function generateTicketsLocked(TicketPurchase $purchase): void
    {
        $hasFlag = Schema::hasColumn('ticket_purchases', 'tickets_generated');

        if (($hasFlag && $purchase->tickets_generated) || $purchase->tickets()->exists()) {
            if ($hasFlag && ! $purchase->tickets_generated) {
                $purchase->forceFill(['tickets_generated' => true])->saveQuietly();
            }

            return;
        }

        $qrFolder = public_path('storage/qrcodes');
        if (! is_dir($qrFolder)) {
            @mkdir($qrFolder, 0775, true);
        }

        $breakdown = $purchase->ticket_breakdown ?: [
            $purchase->ticket_type => ['quantity' => $purchase->quantity],
        ];

        foreach ($breakdown as $type => $line) {
            $quantity = is_array($line) ? (int) ($line['quantity'] ?? 0) : (int) $line;
            for ($i = 0; $i < $quantity; $i++) {
                $ticketCode = $this->uniqueTicketCode();
                $ticket = Ticket::create([
                    'ticket_purchase_id' => $purchase->id,
                    'event_id' => $purchase->event_id,
                    'ticket_code' => $ticketCode,
                    'ticket_type' => (string) $type,
                    'quantity' => 1,
                ]);

                $qrRelative = "storage/qrcodes/{$ticketCode}.png";
                $qrPath = "{$qrFolder}/{$ticketCode}.png";

                try {
                    $qrCode = QrCode::create($ticketCode)
                        ->setSize(300)
                        ->setMargin(10)
                        ->setEncoding(new Encoding('UTF-8'));

                    (new PngWriter())
                        ->write($qrCode)
                        ->saveToFile($qrPath);

                    $ticket->update(['qr_code_path' => $qrRelative]);
                } catch (\Throwable $e) {
                    Log::warning('QR code image generation failed; ticket code still issued', [
                        'ticket_id' => $ticket->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        if ($hasFlag) {
            $purchase->forceFill(['tickets_generated' => true])->saveQuietly();
        }
    }

    private function uniqueTicketCode(): string
    {
        do {
            $code = strtoupper(Str::random(12));
        } while (Ticket::where('ticket_code', $code)->exists());

        return $code;
    }

    private function dispatchPostPurchaseNotifications(TicketPurchase $purchase): void
    {
        $purchase->loadMissing(['user', 'event.organizer.user']);
        $event = $purchase->event;

        if ($purchase->user && $event && ! $purchase->isGift()) {
            Notification::record(
                'ticket_purchase',
                $purchase->user,
                'Tickets Confirmed!',
                "Your payment for {$event->event_name} was successful. Your tickets are ready!",
                $purchase,
                null,
                [
                    'purchase_id' => (int) $purchase->id,
                    'event_id' => (int) $event->id,
                    'event_name' => $event->event_name,
                    'quantity' => (int) $purchase->quantity,
                ],
                'success'
            );
        }

        $organizerUser = $event?->organizer?->user;
        if ($organizerUser && $event && (int) $organizerUser->id !== (int) $purchase->user_id) {
            Notification::record(
                'ticket_sale',
                $organizerUser,
                'Ticket Sale!',
                "Someone just purchased {$purchase->quantity} ticket(s) for your event: {$event->event_name}.",
                $event,
                $purchase->user,
                $event->activityPreview() + ['quantity' => (int) $purchase->quantity],
                'success'
            );
        }

        try {
            SendTicketNotifications::dispatchSync($purchase);
        } catch (\Throwable $e) {
            Log::warning('Ticket notification delivery failed after confirmed purchase', [
                'purchase_id' => $purchase->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
