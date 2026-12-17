<?php

namespace App\Services;

use App\Models\ReputationEvent;
use App\Models\RewardLedger;
use App\Models\RewardRedemption;
use App\Models\TicketPurchase;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Single writer for reward balances and reputation.
 *
 * Invariants enforced here (nothing else mutates users.reward_balance /
 * users.reputation_score — clients can never write them directly):
 *
 *  - Every balance change goes through reward_ledger with balance_after
 *    mirroring users.reward_balance.
 *  - Operations carry an idempotency_key (unique index) so retries and
 *    repeated webhooks cannot double-credit or double-spend.
 *  - Balances are non-negative; a reversal that would overdraw clamps at 0
 *    and records the actually-applied delta.
 *  - One active redemption row per TicketPurchase (unique index); failed or
 *    refunded payments restore the exact amount via reversal.
 */
class RewardService
{
    /* =======================================================================
     |  Quotes / caps
     * ====================================================================== */

    /**
     * Largest token amount that may be applied to this checkout, honoring the
     * configured percentage cap, the user's balance and minimum balance.
     * Returns 0 when tokens were not requested ($requested === null).
     */
    public static function resolveApplicableTokens(User $user, float $totalBase, ?int $requested): int
    {
        if ($requested === null || $requested <= 0 || $totalBase <= 0 || ! config('rewards.enabled', true)) {
            return 0;
        }

        $capPercent = (float) config('rewards.redemption.max_percent', 20);
        $tokenValue = max(0.01, (float) config('rewards.token_value', 1));
        $cap = (int) floor(($totalBase * $capPercent / 100) / $tokenValue);

        $balance = max(0, (int) $user->reward_balance);
        $minBalance = (int) config('rewards.redemption.min_balance', 0);
        if ($balance < $minBalance) {
            $balance = 0;
        }

        return max(0, min((int) $requested, $cap, $balance));
    }

    /**
     * Token side of a checkout quote. total_after_tokens is the base-currency
     * amount still payable after the (capped) token discount.
     *
     * @return array{
     *   balance: int, token_value: float, cap_percent: float,
     *   tokens_requested: int, tokens_applied: int, token_discount: float,
     *   total_base: float, total_after_tokens: float
     * }
     */
    public static function quote(User $user, float $totalBase, ?int $requested): array
    {
        $applied = self::resolveApplicableTokens($user, $totalBase, $requested);
        $discount = round($applied * (float) config('rewards.token_value', 1), 2);

        return [
            'balance' => max(0, (int) $user->reward_balance),
            'token_value' => (float) config('rewards.token_value', 1),
            'cap_percent' => (float) config('rewards.redemption.max_percent', 20),
            'tokens_requested' => max(0, (int) ($requested ?? 0)),
            'tokens_applied' => $applied,
            'token_discount' => $discount,
            'total_base' => round($totalBase, 2),
            'total_after_tokens' => round(max(0, $totalBase - $discount), 2),
        ];
    }

    /* =======================================================================
     |  Ledger primitives
     * ====================================================================== */

    /**
     * Credit tokens. Idempotent when $idempotencyKey is provided.
     * Returns null when nothing was credited ($tokens <= 0).
     */
    public static function earn(
        User $user,
        int $tokens,
        string $reason,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $idempotencyKey = null,
        array $metadata = []
    ): ?RewardLedger {
        if ($tokens <= 0) {
            return null;
        }

        return self::applyDelta($user, $tokens, 'earn', $reason, $sourceType, $sourceId, $idempotencyKey, $metadata);
    }

    /**
     * Debit tokens. Throws RuntimeException when the balance is insufficient.
     * Idempotent when $idempotencyKey is provided.
     */
    public static function spend(
        User $user,
        int $tokens,
        string $reason,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $idempotencyKey = null,
        array $metadata = []
    ): RewardLedger {
        if ($tokens <= 0) {
            throw new RuntimeException('Token amount must be greater than zero.');
        }

        return self::applyDelta($user, -abs($tokens), 'spend', $reason, $sourceType, $sourceId, $idempotencyKey, $metadata);
    }

    /**
     * Reverse a single earn/spend ledger entry exactly once (creates the
     * opposite-signed 'reversal' row, keyed reverse:{id}). A reversal never
     * drives the balance below zero.
     */
    public static function reverseLedger(RewardLedger $entry, string $reason): ?RewardLedger
    {
        if ($entry->type === 'reversal' || $entry->type === 'adjustment') {
            return null;
        }

        return DB::transaction(function () use ($entry, $reason) {
            $key = 'reverse:'.$entry->id;
            $existing = RewardLedger::where('idempotency_key', $key)->first();
            if ($existing) {
                return $existing;
            }

            /** @var User $user */
            $user = User::whereKey($entry->user_id)->lockForUpdate()->first();
            if (! $user) {
                return null;
            }

            $current = max(0, (int) $user->reward_balance);
            $desiredDelta = -$entry->amount; // reversal carries the opposite sign
            $target = $current + $desiredDelta;
            $appliedDelta = $target < 0 ? -$current : $desiredDelta;
            $newBalance = max(0, $current + $appliedDelta);

            if ($target < 0) {
                Log::warning('Reward reversal clamped at zero balance', [
                    'ledger_id' => $entry->id,
                    'user_id' => $user->id,
                    'requested' => -$entry->amount,
                    'applied' => $appliedDelta,
                ]);
            }

            $user->reward_balance = $newBalance;
            $user->save();

            return RewardLedger::create([
                'user_id' => $user->id,
                'type' => 'reversal',
                'amount' => $appliedDelta,
                'balance_after' => $newBalance,
                'source_type' => $entry->source_type,
                'source_id' => $entry->source_id,
                'idempotency_key' => $key,
                'reason' => $reason,
                'metadata' => ['reverses_ledger_id' => $entry->id],
            ]);
        });
    }

    /* =======================================================================
     |  Checkout redemption (tokens applied to a purchase)
     * ====================================================================== */

    /**
     * Spend tokens against a purchase. One redemption row per purchase
     * (unique), so a retried initialize can never double-spend.
     * No-op (returns existing/null) when $tokens <= 0.
     */
    public static function redeemForPurchase(User $user, TicketPurchase $purchase, int $tokens): ?RewardRedemption
    {
        if ($tokens <= 0) {
            return null;
        }

        $existing = RewardRedemption::where('ticket_purchase_id', $purchase->id)->first();
        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($user, $purchase, $tokens) {
            $again = RewardRedemption::where('ticket_purchase_id', $purchase->id)->first();
            if ($again) {
                return $again;
            }

            $ledger = self::spend(
                $user,
                $tokens,
                'Applied at checkout',
                TicketPurchase::class,
                (int) $purchase->id,
                'purchase:'.$purchase->id.':tokens',
                ['event_id' => $purchase->event_id]
            );

            return RewardRedemption::create([
                'user_id' => $user->id,
                'ticket_purchase_id' => $purchase->id,
                'reward_ledger_id' => $ledger->id,
                'amount' => $tokens,
                'status' => 'active',
            ]);
        });
    }

    /**
     * Restore tokens for a failed or refunded purchase. Safe to call any
     * number of times (only active redemptions are reversed).
     * Returns true when a redemption was actually reversed.
     */
    public static function reverseForPurchase(TicketPurchase $purchase, string $reason = 'Payment failed or refunded'): bool
    {
        return (bool) DB::transaction(function () use ($purchase, $reason) {
            $redemption = RewardRedemption::where('ticket_purchase_id', $purchase->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();
            if (! $redemption) {
                return false;
            }

            $ledger = RewardLedger::find($redemption->reward_ledger_id);
            if ($ledger) {
                self::reverseLedger($ledger, $reason);
            }

            $redemption->update(['status' => 'reversed', 'reversed_at' => now()]);

            return true;
        });
    }

    /* =======================================================================
     |  Earning
     * ====================================================================== */

    /**
     * Call once when a purchase transitions to paid (first time). Credits the
     * configured token percentage of base_total plus reputation points.
     * Idempotent: replayed webhooks find the existing ledger/subject rows.
     */
    public static function earnForPaidPurchase(TicketPurchase $purchase): void
    {
        $payerId = $purchase->payerUserId();
        if (! $payerId) {
            return;
        }

        $user = User::find($payerId);
        if (! $user || ! config('rewards.enabled', true)) {
            return;
        }

        $rule = (array) config('rewards.earn.ticket_purchase', []);
        $base = (float) ($purchase->base_total ?? 0);
        if ($base <= 0) {
            $base = (float) ($purchase->total ?? 0);
        }

        $percent = (float) ($rule['tokens_percent'] ?? 0);
        $maxTokens = (int) ($rule['max_tokens'] ?? PHP_INT_MAX);
        $tokens = $percent > 0
            ? min((int) round($base * $percent / 100), $maxTokens)
            : 0;

        self::earn(
            $user,
            $tokens,
            (string) ($rule['label'] ?? 'Ticket purchase reward'),
            TicketPurchase::class,
            (int) $purchase->id,
            'purchase:'.$purchase->id.':earn',
            ['event_id' => $purchase->event_id]
        );

        self::recordReputation(
            $user,
            'ticket_purchase',
            (int) ($rule['reputation'] ?? 0),
            TicketPurchase::class,
            (int) $purchase->id,
            null,
            ['event_id' => $purchase->event_id]
        );
    }

    /**
     * Apply a reputation delta for a rule, writing reputation_events and
     * bumping users.reputation_score (floored at 0). Replay-safe for
     * (user, event, subject) triples via the unique index.
     * Returns null when nothing changed.
     */
    public static function recordReputation(
        User $user,
        string $eventKey,
        int $points,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?int $actorId = null,
        array $metadata = []
    ): ?ReputationEvent {
        if ($points === 0 || ! config('rewards.enabled', true)) {
            return null;
        }

        if ($subjectType !== null && $subjectId !== null) {
            $existing = ReputationEvent::where('user_id', $user->id)
                ->where('event', $eventKey)
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        try {
            return DB::transaction(function () use ($user, $eventKey, $points, $subjectType, $subjectId, $actorId, $metadata) {
                /** @var User $locked */
                $locked = User::whereKey($user->id)->lockForUpdate()->first() ?? $user;
                $current = max(0, (int) $locked->reputation_score);
                $scoreAfter = max(0, $current + $points);
                $applied = $scoreAfter - $current;

                if ($applied === 0) {
                    return null;
                }

                $locked->reputation_score = $scoreAfter;
                $locked->save();

                return ReputationEvent::create([
                    'user_id' => $locked->id,
                    'actor_id' => $actorId,
                    'event' => $eventKey,
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                    'points' => $applied,
                    'score_after' => $scoreAfter,
                    'metadata' => $metadata ?: null,
                ]);
            });
        } catch (QueryException $e) {
            // Unique violation on (user, event, subject): a concurrent caller
            // already recorded it — return the existing row.
            $existing = ReputationEvent::where('user_id', $user->id)
                ->where('event', $eventKey)
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->first();
            if ($existing) {
                return $existing;
            }

            throw $e;
        }
    }

    /* =======================================================================
     |  Internals
     * ====================================================================== */

    /**
     * Apply a signed balance delta inside a transaction. The user row lock
     * serializes concurrent operations per user, and the idempotency check
     * runs after acquiring it, making replay safe.
     */
    private static function applyDelta(
        User $user,
        int $delta,
        string $type,
        string $reason,
        ?string $sourceType,
        ?int $sourceId,
        ?string $idempotencyKey,
        array $metadata
    ): RewardLedger {
        return DB::transaction(function () use ($user, $delta, $type, $reason, $sourceType, $sourceId, $idempotencyKey, $metadata) {
            if ($idempotencyKey !== null) {
                $existing = RewardLedger::where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $existing;
                }
            }

            /** @var User $locked */
            $locked = User::whereKey($user->id)->lockForUpdate()->first() ?? $user;
            $current = max(0, (int) $locked->reward_balance);
            $newBalance = $current + $delta;

            if ($newBalance < 0) {
                throw new RuntimeException('Insufficient reward token balance.');
            }

            $locked->reward_balance = $newBalance;
            $locked->save();

            try {
                return RewardLedger::create([
                    'user_id' => $locked->id,
                    'type' => $type,
                    'amount' => $delta,
                    'balance_after' => $newBalance,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'idempotency_key' => $idempotencyKey,
                    'reason' => $reason,
                    'metadata' => $metadata ?: null,
                ]);
            } catch (QueryException $e) {
                // Unique idempotency_key race: the operation already happened.
                if ($idempotencyKey !== null) {
                    $existing = RewardLedger::where('idempotency_key', $idempotencyKey)->first();
                    if ($existing) {
                        // Restore the balance this attempt just applied.
                        $locked->reward_balance = $current;
                        $locked->save();

                        return $existing;
                    }
                }

                throw $e;
            }
        });
    }
}

