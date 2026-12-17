<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventWishlistItem extends Model
{
    public const VISIBILITY_PUBLIC = 'public';
    public const VISIBILITY_FOLLOWERS = 'followers';
    public const VISIBILITY_FRIENDS = 'friends';
    public const VISIBILITY_PRIVATE = 'private';

    public const VISIBILITIES = [
        self::VISIBILITY_PUBLIC,
        self::VISIBILITY_FOLLOWERS,
        self::VISIBILITY_FRIENDS,
        self::VISIBILITY_PRIVATE,
    ];

    public const STATUS_ACTIVE = 'active';
    public const STATUS_FULFILLED = 'fulfilled';

    public const OCCASIONS = [
        'birthday',
        'graduation',
        'anniversary',
        'first_vip',
        'squad_night',
        'dream_show',
    ];

    protected $fillable = [
        'user_id',
        'event_id',
        'preferred_ticket_type',
        'desired_quantity',
        'fulfilled_quantity',
        'note',
        'occasion_type',
        'celebration_date',
        'visibility',
        'status',
        'fulfilled_at',
        'fulfilled_by_user_id',
    ];

    protected $casts = [
        'desired_quantity' => 'integer',
        'fulfilled_quantity' => 'integer',
        'celebration_date' => 'date',
        'fulfilled_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function fulfilledBy()
    {
        return $this->belongsTo(User::class, 'fulfilled_by_user_id');
    }

    public function giftPurchases()
    {
        return $this->hasMany(TicketPurchase::class, 'wishlist_item_id');
    }

    public function pool()
    {
        return $this->hasOne(WishlistGiftPool::class, 'wishlist_item_id');
    }

    public function isFulfilled(): bool
    {
        return $this->status === self::STATUS_FULFILLED
            || (int) $this->fulfilled_quantity >= max(1, (int) $this->desired_quantity);
    }

    public function remainingQuantity(): int
    {
        return max(0, (int) $this->desired_quantity - (int) $this->fulfilled_quantity);
    }
}
