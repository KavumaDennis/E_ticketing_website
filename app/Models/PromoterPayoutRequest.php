<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PromoterPayoutRequest extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PAID = 'paid';
    public const STATUS_REJECTED = 'rejected';

    public const CHANNEL_BANK_TRANSFER = 'bank_transfer';
    public const CHANNEL_PAYPAL = 'paypal';
    public const CHANNEL_WISE = 'wise';
    public const CHANNEL_MOBILE_MONEY = 'mobile_money';
    public const CHANNEL_MTN_MOMO = 'mtn_momo';
    public const CHANNEL_AIRTEL_MONEY = 'airtel_money';

    protected $fillable = [
        'user_id',
        'amount',
        'currency',
        'country_code',
        'channel',
        'phone',
        'account_name',
        'payout_details',
        'status',
        'provider_reference',
        'admin_note',
        'processed_by',
        'processed_at',
    ];

    protected $casts = [
        'amount' => 'float',
        'payout_details' => 'array',
        'processed_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function processor()
    {
        return $this->belongsTo(User::class, 'processed_by');
    }
}
