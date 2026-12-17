<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreatorAttribution extends Model
{
    protected $fillable = [
        'event_id',
        'promoter_user_id',
        'source_type',
        'source_id',
        'visitor_user_id',
        'referral_code',
        'session_token',
        'converted_purchase_id',
        'commission_amount',
        'tokens_awarded',
        'converted_at',
        'expires_at',
    ];

    protected $casts = [
        'commission_amount' => 'float',
        'tokens_awarded' => 'integer',
        'converted_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function promoter()
    {
        return $this->belongsTo(User::class, 'promoter_user_id');
    }

    public function visitor()
    {
        return $this->belongsTo(User::class, 'visitor_user_id');
    }

    public function convertedPurchase()
    {
        return $this->belongsTo(TicketPurchase::class, 'converted_purchase_id');
    }
}
