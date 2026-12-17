<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventPassportStamp extends Model
{
    protected $fillable = [
        'user_id',
        'event_id',
        'ticket_check_in_id',
        'stamp_code',
        'city',
        'country',
        'vibe_peak_score',
        'rarity',
        'highlight_media_url',
        'issued_at',
    ];

    protected $casts = [
        'vibe_peak_score' => 'integer',
        'issued_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function checkIn()
    {
        return $this->belongsTo(TicketCheckIn::class, 'ticket_check_in_id');
    }
}
