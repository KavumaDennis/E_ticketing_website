<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketPurchase extends Model
{
    protected $fillable = [
        'user_id',        // optional but required for dashboard
        'event_id',
        'ticket_type',
        'quantity',
        'total',
        'base_total',
        'service_fee',
        'platform_fee_percent',
        'total_base',
        'currency',
        'base_currency',
        'fx_rate',
        'fx_source',
        'fx_at',
        'phone',
        'payment_method',
        'flw_ref',

        'reference_id',
        'external_id',

        'status',         // pending, paid, failed
        'paid_at',
        'promo_code_id',
        'promo_redeemed',
        'ticket_breakdown',
    ];

    protected $casts = [
        'paid_at' => 'datetime',
        'fx_at' => 'datetime',
        'promo_redeemed' => 'boolean',
        'ticket_breakdown' => 'array',
    ];

    /* ===================== RELATIONSHIPS ===================== */

    // Each purchase belongs to an event
    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    // Purchase owner (dashboard, orders page)
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // A purchase can have many tickets (quantity based)
    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }

    public function flags()
    {
        return $this->hasMany(PaymentFlag::class);
    }

    /* ===================== HELPERS ===================== */

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }
}
