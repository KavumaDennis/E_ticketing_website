<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RewardRedemption extends Model
{
    protected $fillable = [
        'user_id',
        'ticket_purchase_id',
        'reward_ledger_id',
        'amount',
        'status',
        'reversed_at',
    ];

    protected $casts = [
        'amount' => 'integer',
        'reversed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(TicketPurchase::class, 'ticket_purchase_id');
    }

    public function ledger(): BelongsTo
    {
        return $this->belongsTo(RewardLedger::class, 'reward_ledger_id');
    }
}
