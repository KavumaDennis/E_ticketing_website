<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A recommendation that travelled in a direct message. A paid ticket for the
 * recipient marks it converted, which is the only thing that earns an
 * ambassador reward — a share alone is not a successful recommendation.
 */
class EventRecommendation extends Model
{
    protected $fillable = [
        'event_id',
        'referrer_id',
        'recipient_id',
        'message_id',
        'converted_at',
    ];

    protected $casts = [
        'converted_at' => 'datetime',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function referrer()
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    public function recipient()
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    public function message()
    {
        return $this->belongsTo(Message::class);
    }
}
