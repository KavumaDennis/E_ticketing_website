<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class TicketGiftOrder extends Model
{
    protected $fillable = [
        'uuid',
        'idempotency_key',
        'gifter_id',
        'recipient_id',
        'message',
        'is_anonymous',
        'reveal_at_checkin',
        'revealed_at',
        'thank_you_note',
        'thanked_at',
        'base_total',
        'service_fee',
        'total',
        'currency',
        'payment_method',
        'external_id',
        'flw_ref',
        'status',
        'tokens_applied',
        'tokens_awarded',
        'paid_at',
    ];

    protected $casts = [
        'is_anonymous' => 'boolean',
        'reveal_at_checkin' => 'boolean',
        'revealed_at' => 'datetime',
        'thanked_at' => 'datetime',
        'base_total' => 'float',
        'service_fee' => 'float',
        'total' => 'float',
        'tokens_applied' => 'integer',
        'tokens_awarded' => 'integer',
        'paid_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (TicketGiftOrder $order) {
            if (! $order->uuid) {
                $order->uuid = (string) Str::uuid();
            }
        });
    }

    public function gifter()
    {
        return $this->belongsTo(User::class, 'gifter_id');
    }

    public function recipient()
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    public function purchases()
    {
        return $this->hasMany(TicketPurchase::class, 'gift_order_id');
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }
}
