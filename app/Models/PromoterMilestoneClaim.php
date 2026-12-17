<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PromoterMilestoneClaim extends Model
{
    protected $fillable = [
        'event_id',
        'user_id',
        'milestone_target',
        'sales_count_at_claim',
        'reward_type',
        'ticket_purchase_id',
        'claimed_at',
    ];

    protected $casts = [
        'milestone_target' => 'integer',
        'sales_count_at_claim' => 'integer',
        'claimed_at' => 'datetime',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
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
