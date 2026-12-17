<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketPurchase extends Model
{
    protected $fillable = [
        'user_id',        // ticket holder (recipient when gifted)
        'gifted_by_user_id',
        'gift_order_id',
        'wishlist_item_id',
        'referred_by_user_id',
        'attribution_id',
        'promoter_commission_amount',
        'commission_status',
        'commission_clears_at',
        'squad_drop_id',
        'gift_message',
        'is_anonymous_gift',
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
        'tickets_generated',
    ];

    protected $casts = [
        'paid_at' => 'datetime',
        'fx_at' => 'datetime',
        'promo_redeemed' => 'boolean',
        'ticket_breakdown' => 'array',
        'tickets_generated' => 'boolean',
        'is_anonymous_gift' => 'boolean',
        'promoter_commission_amount' => 'float',
        'commission_clears_at' => 'datetime',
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

    public function giftedBy()
    {
        return $this->belongsTo(User::class, 'gifted_by_user_id');
    }

    public function giftOrder()
    {
        return $this->belongsTo(TicketGiftOrder::class, 'gift_order_id');
    }

    public function wishlistItem()
    {
        return $this->belongsTo(EventWishlistItem::class, 'wishlist_item_id');
    }

    public function referredBy()
    {
        return $this->belongsTo(User::class, 'referred_by_user_id');
    }

    public function attribution()
    {
        return $this->belongsTo(CreatorAttribution::class, 'attribution_id');
    }

    public function squadDrop()
    {
        return $this->belongsTo(EventSquadDrop::class, 'squad_drop_id');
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

    public function isGift(): bool
    {
        return $this->gifted_by_user_id !== null
            && (int) $this->gifted_by_user_id !== (int) $this->user_id;
    }

    /** The account that paid for this order (the gifter on a gift, otherwise the ticket holder). */
    public function payerUserId(): ?int
    {
        $id = $this->gifted_by_user_id ?: $this->user_id;

        return $id === null ? null : (int) $id;
    }

    public function payer(): ?User
    {
        $id = $this->payerUserId();

        return $id === null ? null : User::find($id);
    }
}
