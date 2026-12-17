<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class WishlistGiftPool extends Model
{
    public const STATUS_OPEN = 'open';
    public const STATUS_FUNDED = 'funded';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_CREDITED = 'credited';

    protected $fillable = [
        'uuid',
        'wishlist_item_id',
        'recipient_user_id',
        'event_id',
        'ticket_tier',
        'desired_quantity',
        'target_amount',
        'raised_amount',
        'currency',
        'occasion_label',
        'occasion_type',
        'celebration_date',
        'status',
        'fulfilled_purchase_id',
        'funded_at',
        'expires_at',
        'fallback_credit_tokens',
    ];

    protected $casts = [
        'desired_quantity' => 'integer',
        'target_amount' => 'float',
        'raised_amount' => 'float',
        'celebration_date' => 'date',
        'funded_at' => 'datetime',
        'expires_at' => 'datetime',
        'fallback_credit_tokens' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (WishlistGiftPool $pool) {
            if (! $pool->uuid) {
                $pool->uuid = (string) Str::uuid();
            }
        });
    }

    public function wishlistItem()
    {
        return $this->belongsTo(EventWishlistItem::class, 'wishlist_item_id');
    }

    public function recipient()
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function contributions()
    {
        return $this->hasMany(WishlistPoolContribution::class, 'pool_id');
    }
}
