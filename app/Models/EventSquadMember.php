<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventSquadMember extends Model
{
    public const STATUS_JOINED = 'joined';
    public const STATUS_PAID = 'paid';

    protected $fillable = [
        'squad_drop_id',
        'user_id',
        'ticket_purchase_id',
        'status',
        'joined_at',
        'paid_at',
        'perk_awarded_at',
        'checked_in_at',
        'nudged_at',
    ];

    protected $casts = [
        'joined_at' => 'datetime',
        'paid_at' => 'datetime',
        'perk_awarded_at' => 'datetime',
        'checked_in_at' => 'datetime',
        'nudged_at' => 'datetime',
    ];

    public function squadDrop()
    {
        return $this->belongsTo(EventSquadDrop::class, 'squad_drop_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function ticketPurchase()
    {
        return $this->belongsTo(TicketPurchase::class);
    }
}
