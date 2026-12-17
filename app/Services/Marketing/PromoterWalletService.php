<?php

namespace App\Services\Marketing;

use App\Models\Notification;
use App\Models\PromoterPayoutRequest;
use App\Models\PromoterWalletLedger;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Services\RewardService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Single authoritative writer for cashable promoter earnings (UGX).
 *
 * Security invariant: cashable UGX can ONLY enter this wallet from verified
 * paid ticket commissions or organizer-funded challenge cash prizes — never
 * from unbacked social engagement tokens.
 */
class PromoterWalletService
{
    public function creditPendingCommission(
        User $promoter,
        float $amount,
        TicketPurchase $purchase,
        string $reason = 'Promoter commission (pending clearance)'
    ): ?PromoterWalletLedger {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return null;
        }

        $idempotencyKey = 'comm_pending:'.$purchase->id;

        return DB::transaction(function () use ($promoter, $amount, $purchase, $reason, $idempotencyKey) {
            $existing = PromoterWalletLedger::where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $existing;
            }

            /** @var User $locked */
            $locked = User::whereKey($promoter->id)->lockForUpdate()->firstOrFail();
            $newPending = round(max(0.0, (float) $locked->promoter_pending_balance) + $amount, 2);
            $cash = round(max(0.0, (float) $locked->promoter_cash_balance), 2);

            $locked->promoter_pending_balance = $newPending;
            $locked->save();

            return PromoterWalletLedger::create([
                'user_id' => $locked->id,
                'type' => 'commission_pending',
                'amount' => $amount,
                'balance_after' => $cash,
                'pending_after' => $newPending,
                'source_type' => TicketPurchase::class,
                'source_id' => $purchase->id,
                'idempotency_key' => $idempotencyKey,
                'reason' => $reason,
                'metadata' => [
                    'event_id' => (int) $purchase->event_id,
                    'purchase_id' => (int) $purchase->id,
                    'clears_at' => optional($purchase->commission_clears_at)->toIso8601String(),
                ],
            ]);
        });
    }

    public function creditDirectCashPrize(
        User $user,
        float $amount,
        string $reason,
        string $sourceType,
        int $sourceId,
        string $idempotencyKey,
        array $metadata = []
    ): ?PromoterWalletLedger {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return null;
        }

        return DB::transaction(function () use ($user, $amount, $reason, $sourceType, $sourceId, $idempotencyKey, $metadata) {
            $existing = PromoterWalletLedger::where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $existing;
            }

            /** @var User $locked */
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $newCash = round(max(0.0, (float) $locked->promoter_cash_balance) + $amount, 2);
            $pending = round(max(0.0, (float) $locked->promoter_pending_balance), 2);

            $locked->promoter_cash_balance = $newCash;
            $locked->save();

            return PromoterWalletLedger::create([
                'user_id' => $locked->id,
                'type' => 'challenge_prize',
                'amount' => $amount,
                'balance_after' => $newCash,
                'pending_after' => $pending,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'idempotency_key' => $idempotencyKey,
                'reason' => $reason,
                'metadata' => $metadata ?: null,
            ]);
        });
    }

    /**
     * Move eligible pending commissions into cashable balance once their clearing
     * window (default 24h after verified payment) has elapsed.
     */
    public function clearEligibleCommissions(?int $userId = null): int
    {
        $query = TicketPurchase::query()
            ->where('status', 'paid')
            ->where('commission_status', 'pending')
            ->where('promoter_commission_amount', '>', 0)
            ->whereNotNull('referred_by_user_id')
            ->where(function ($q) {
                $q->whereNull('commission_clears_at')
                    ->orWhere('commission_clears_at', '<=', now());
            });

        if ($userId !== null) {
            $query->where('referred_by_user_id', $userId);
        }

        $clearedCount = 0;

        foreach ($query->pluck('id') as $purchaseId) {
            $cleared = DB::transaction(function () use ($purchaseId) {
                /** @var TicketPurchase|null $purchase */
                $purchase = TicketPurchase::whereKey($purchaseId)->lockForUpdate()->first();
                if (! $purchase || $purchase->commission_status !== 'pending' || ! $purchase->referred_by_user_id) {
                    return false;
                }

                $amount = round((float) $purchase->promoter_commission_amount, 2);
                if ($amount <= 0) {
                    $purchase->update(['commission_status' => 'cleared']);

                    return false;
                }

                $idempotencyKey = 'comm_cleared:'.$purchase->id;
                if (PromoterWalletLedger::where('idempotency_key', $idempotencyKey)->exists()) {
                    $purchase->update(['commission_status' => 'cleared']);

                    return false;
                }

                /** @var User|null $promoter */
                $promoter = User::whereKey($purchase->referred_by_user_id)->lockForUpdate()->first();
                if (! $promoter) {
                    return false;
                }

                $newPending = round(max(0.0, (float) $promoter->promoter_pending_balance - $amount), 2);
                $newCash = round(max(0.0, (float) $promoter->promoter_cash_balance) + $amount, 2);

                $promoter->promoter_pending_balance = $newPending;
                $promoter->promoter_cash_balance = $newCash;
                $promoter->save();

                $purchase->update(['commission_status' => 'cleared']);

                PromoterWalletLedger::create([
                    'user_id' => $promoter->id,
                    'type' => 'commission_cleared',
                    'amount' => $amount,
                    'balance_after' => $newCash,
                    'pending_after' => $newPending,
                    'source_type' => TicketPurchase::class,
                    'source_id' => $purchase->id,
                    'idempotency_key' => $idempotencyKey,
                    'reason' => 'Commission cleared to cashable balance',
                    'metadata' => [
                        'event_id' => (int) $purchase->event_id,
                        'purchase_id' => (int) $purchase->id,
                    ],
                ]);

                return true;
            });

            if ($cleared) {
                $clearedCount++;
            }
        }

        return $clearedCount;
    }

    /**
     * Reverse a pending commission when a ticket purchase is refunded or disputed,
     * ensuring neither the platform nor the organizer ever pays out on reversed sales.
     */
    public function reversePendingCommission(
        TicketPurchase $purchase,
        string $reason = 'Commission reversed due to ticket refund/dispute'
    ): bool {
        return DB::transaction(function () use ($purchase, $reason) {
            /** @var TicketPurchase|null $lockedPurchase */
            $lockedPurchase = TicketPurchase::whereKey($purchase->id)->lockForUpdate()->first();
            if (! $lockedPurchase || $lockedPurchase->commission_status !== 'pending' || ! $lockedPurchase->referred_by_user_id) {
                return false;
            }

            $amount = round((float) $lockedPurchase->promoter_commission_amount, 2);
            if ($amount <= 0) {
                $lockedPurchase->update(['commission_status' => 'reversed']);

                return false;
            }

            $idempotencyKey = 'comm_reversed:'.$lockedPurchase->id;
            if (PromoterWalletLedger::where('idempotency_key', $idempotencyKey)->exists()) {
                return false;
            }

            /** @var User|null $promoter */
            $promoter = User::whereKey($lockedPurchase->referred_by_user_id)->lockForUpdate()->first();
            if (! $promoter) {
                return false;
            }

            $newPending = round(max(0.0, (float) $promoter->promoter_pending_balance - $amount), 2);
            $cash = round(max(0.0, (float) $promoter->promoter_cash_balance), 2);
            $promoter->promoter_pending_balance = $newPending;
            $promoter->save();

            $lockedPurchase->update(['commission_status' => 'reversed']);

            $campaign = \App\Models\EventMarketingCampaign::where('event_id', $lockedPurchase->event_id)
                ->lockForUpdate()
                ->first();
            if ($campaign) {
                $campaign->total_commission_spent_ugx = max(
                    0.0,
                    round((float) $campaign->total_commission_spent_ugx - $amount, 2)
                );
                $campaign->save();
            }

            PromoterWalletLedger::create([
                'user_id' => $promoter->id,
                'type' => 'commission_reversed',
                'amount' => -$amount,
                'balance_after' => $cash,
                'pending_after' => $newPending,
                'source_type' => TicketPurchase::class,
                'source_id' => $lockedPurchase->id,
                'idempotency_key' => $idempotencyKey,
                'reason' => $reason,
                'metadata' => [
                    'event_id' => (int) $lockedPurchase->event_id,
                    'purchase_id' => (int) $lockedPurchase->id,
                ],
            ]);

            return true;
        });
    }

    /**
     * Request a real-money international cashout (Bank Transfer, PayPal, Wise, or Mobile Money).
     */
    public function requestPayout(
        User $user,
        float $amount,
        string $channel,
        string $destination,
        ?string $accountName = null,
        ?string $currency = null,
        ?string $countryCode = null,
        ?array $payoutDetails = null
    ): PromoterPayoutRequest {
        $amount = round($amount, 2);
        $walletCurrency = strtoupper($currency ?: (string) config('marketing.wallet.currency', 'UGX'));
        $minPayout = (float) config('marketing.wallet.min_payout_ugx', 10000);
        $allowedChannels = (array) config('marketing.wallet.channels', [
            'bank_transfer',
            'paypal',
            'wise',
            'mobile_money',
            'mtn_momo',
            'airtel_money',
        ]);

        if ($amount < $minPayout) {
            throw new RuntimeException('Minimum cashout is '.$walletCurrency.' '.number_format($minPayout, 0).'.');
        }

        if (! in_array($channel, $allowedChannels, true)) {
            throw new RuntimeException('Unsupported payout channel.');
        }

        $isPhoneChannel = in_array($channel, ['mtn_momo', 'airtel_money', 'mobile_money'], true);
        $cleanDestination = $isPhoneChannel
            ? (User::normalisePhone($destination) ?? trim($destination))
            : trim($destination);

        if ($cleanDestination === '') {
            throw new RuntimeException(
                $isPhoneChannel
                    ? 'Please provide a valid mobile money phone number.'
                    : 'Please provide a valid payout account (email, IBAN, or account number).'
            );
        }

        $channelLabels = [
            'bank_transfer' => 'Bank Transfer',
            'paypal' => 'PayPal',
            'wise' => 'Wise',
            'mobile_money' => 'Mobile Money',
            'mtn_momo' => 'MTN MoMo',
            'airtel_money' => 'Airtel Money',
        ];
        $channelLabel = $channelLabels[$channel] ?? strtoupper(str_replace('_', ' ', $channel));

        return DB::transaction(function () use ($user, $amount, $channel, $channelLabel, $cleanDestination, $accountName, $walletCurrency, $countryCode, $payoutDetails) {
            /** @var User $locked */
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $available = round(max(0.0, (float) $locked->promoter_cash_balance), 2);

            if ($available < $amount) {
                throw new RuntimeException('Insufficient cashable promoter balance.');
            }

            $newCash = round($available - $amount, 2);
            $pending = round(max(0.0, (float) $locked->promoter_pending_balance), 2);

            $locked->promoter_cash_balance = $newCash;
            $locked->save();

            $payout = PromoterPayoutRequest::create([
                'user_id' => $locked->id,
                'amount' => $amount,
                'currency' => $walletCurrency,
                'country_code' => $countryCode ? strtoupper(trim($countryCode)) : null,
                'channel' => $channel,
                'phone' => $cleanDestination,
                'account_name' => $accountName ?: $locked->full_name ?: $locked->username,
                'payout_details' => $payoutDetails ?: null,
                'status' => PromoterPayoutRequest::STATUS_PENDING,
            ]);

            PromoterWalletLedger::create([
                'user_id' => $locked->id,
                'type' => 'payout_request',
                'amount' => -$amount,
                'balance_after' => $newCash,
                'pending_after' => $pending,
                'source_type' => PromoterPayoutRequest::class,
                'source_id' => $payout->id,
                'idempotency_key' => 'payout_req:'.$payout->id,
                'reason' => "Cashout requested ({$channelLabel})",
                'metadata' => [
                    'payout_id' => $payout->id,
                    'channel' => $channel,
                    'destination' => $cleanDestination,
                    'currency' => $walletCurrency,
                ],
            ]);

            return $payout;
        });
    }

    /**
     * Admin approve/pay or reject (with automatic refund) a promoter cashout request.
     */
    public function decidePayout(
        PromoterPayoutRequest $payout,
        User $admin,
        string $status,
        ?string $providerReference = null,
        ?string $adminNote = null
    ): PromoterPayoutRequest {
        if (! in_array($status, [PromoterPayoutRequest::STATUS_PROCESSING, PromoterPayoutRequest::STATUS_PAID, PromoterPayoutRequest::STATUS_REJECTED], true)) {
            throw new RuntimeException('Invalid payout decision status.');
        }

        return DB::transaction(function () use ($payout, $admin, $status, $providerReference, $adminNote) {
            /** @var PromoterPayoutRequest $lockedPayout */
            $lockedPayout = PromoterPayoutRequest::whereKey($payout->id)->lockForUpdate()->firstOrFail();

            if (in_array($lockedPayout->status, [PromoterPayoutRequest::STATUS_PAID, PromoterPayoutRequest::STATUS_REJECTED], true)) {
                return $lockedPayout;
            }

            $lockedPayout->update([
                'status' => $status,
                'provider_reference' => $providerReference ?? $lockedPayout->provider_reference,
                'admin_note' => $adminNote ?? $lockedPayout->admin_note,
                'processed_by' => $admin->id,
                'processed_at' => now(),
            ]);

            if ($status === PromoterPayoutRequest::STATUS_REJECTED) {
                /** @var User $promoter */
                $promoter = User::whereKey($lockedPayout->user_id)->lockForUpdate()->firstOrFail();
                $refund = round((float) $lockedPayout->amount, 2);
                $newCash = round(max(0.0, (float) $promoter->promoter_cash_balance) + $refund, 2);
                $pending = round(max(0.0, (float) $promoter->promoter_pending_balance), 2);

                $promoter->promoter_cash_balance = $newCash;
                $promoter->save();

                PromoterWalletLedger::create([
                    'user_id' => $promoter->id,
                    'type' => 'payout_refund',
                    'amount' => $refund,
                    'balance_after' => $newCash,
                    'pending_after' => $pending,
                    'source_type' => PromoterPayoutRequest::class,
                    'source_id' => $lockedPayout->id,
                    'idempotency_key' => 'payout_refund:'.$lockedPayout->id,
                    'reason' => 'Cashout rejected — balance refunded',
                    'metadata' => [
                        'payout_id' => $lockedPayout->id,
                        'admin_note' => $adminNote,
                    ],
                ]);
            }

            $promoterUser = $lockedPayout->user;
            if ($promoterUser) {
                $curr = strtoupper((string) ($lockedPayout->currency ?: config('marketing.wallet.currency', 'UGX')));
                $title = $status === PromoterPayoutRequest::STATUS_PAID
                    ? 'Cashout Sent!'
                    : ($status === PromoterPayoutRequest::STATUS_REJECTED ? 'Cashout Refunded' : 'Cashout Processing');
                $body = $status === PromoterPayoutRequest::STATUS_PAID
                    ? $curr.' '.number_format((float) $lockedPayout->amount, 0).' has been sent to '.$lockedPayout->phone.'.'
                    : ($status === PromoterPayoutRequest::STATUS_REJECTED
                        ? 'Your '.$curr.' '.number_format((float) $lockedPayout->amount, 0).' cashout was rejected and refunded to your Creator Wallet.'
                        : 'Your cashout request is now being processed.');

                Notification::record(
                    'promoter_payout',
                    $promoterUser,
                    $title,
                    $body,
                    $lockedPayout,
                    null,
                    ['payout_id' => $lockedPayout->id, 'status' => $status, 'amount' => (float) $lockedPayout->amount],
                    $status === PromoterPayoutRequest::STATUS_PAID ? 'success' : 'info'
                );
            }

            return $lockedPayout->fresh();
        });
    }

    /**
     * Convert cashable promoter UGX into Akavaako Ecosystem Reward Tokens with a +10% bonus!
     *
     * @return array{cash_debited: float, tokens_credited: int, bonus_tokens: int, cash_balance: float, reward_balance: int}
     */
    public function convertCashToTokens(User $user, float $amount): array
    {
        $amount = round($amount, 2);
        $curr = strtoupper((string) config('marketing.wallet.currency', 'UGX'));
        if ($amount < 1000) {
            throw new RuntimeException('Minimum conversion amount is '.$curr.' 1,000.');
        }

        $bonusPercent = (float) config('marketing.wallet.cash_to_tokens_bonus_percent', 10);
        $baseTokens = (int) floor($amount);
        $bonusTokens = (int) floor($baseTokens * ($bonusPercent / 100));
        $totalTokens = $baseTokens + $bonusTokens;

        return DB::transaction(function () use ($user, $amount, $totalTokens, $bonusTokens, $bonusPercent) {
            /** @var User $locked */
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $available = round(max(0.0, (float) $locked->promoter_cash_balance), 2);

            if ($available < $amount) {
                throw new RuntimeException('Insufficient cashable promoter balance.');
            }

            $newCash = round($available - $amount, 2);
            $pending = round(max(0.0, (float) $locked->promoter_pending_balance), 2);

            $locked->promoter_cash_balance = $newCash;
            $locked->save();

            $ledger = PromoterWalletLedger::create([
                'user_id' => $locked->id,
                'type' => 'token_conversion',
                'amount' => -$amount,
                'balance_after' => $newCash,
                'pending_after' => $pending,
                'source_type' => User::class,
                'source_id' => $locked->id,
                'idempotency_key' => 'cash_to_tok:'.$locked->id.':'.uniqid('', true),
                'reason' => "Converted to {$totalTokens} ecosystem tokens (+{$bonusPercent}% bonus)",
                'metadata' => [
                    'tokens_credited' => $totalTokens,
                    'bonus_tokens' => $bonusTokens,
                ],
            ]);

            RewardService::earn(
                $locked,
                $totalTokens,
                "Creator earnings converted (+{$bonusPercent}% bonus)",
                PromoterWalletLedger::class,
                (int) $ledger->id,
                'promoter_conv:'.$ledger->id,
                ['cash_debited' => $amount, 'bonus_tokens' => $bonusTokens]
            );

            $locked->refresh();

            return [
                'cash_debited' => $amount,
                'tokens_credited' => $totalTokens,
                'bonus_tokens' => $bonusTokens,
                'cash_balance' => (float) $locked->promoter_cash_balance,
                'reward_balance' => (int) $locked->reward_balance,
            ];
        });
    }
}
