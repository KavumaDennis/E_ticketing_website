<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RewardLedger extends Model
{
    protected $table = 'reward_ledger';

    protected $fillable = [
        'user_id',
        'type',
        'amount',
        'balance_after',
        'source_type',
        'source_id',
        'idempotency_key',
        'reason',
        'metadata',
    ];

    protected $casts = [
        'amount' => 'integer',
        'balance_after' => 'integer',
        'metadata' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Polymorphic origin of this entry (TicketPurchase for checkout spend/earn).
     */
    public function source()
    {
        return $this->morphTo();
    }
}
