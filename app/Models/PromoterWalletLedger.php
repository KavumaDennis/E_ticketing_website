<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PromoterWalletLedger extends Model
{
    protected $table = 'promoter_wallet_ledger';

    protected $fillable = [
        'user_id',
        'type',
        'amount',
        'balance_after',
        'pending_after',
        'source_type',
        'source_id',
        'idempotency_key',
        'reason',
        'metadata',
    ];

    protected $casts = [
        'amount' => 'float',
        'balance_after' => 'float',
        'pending_after' => 'float',
        'metadata' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
