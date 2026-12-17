<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventCrowdPrompt extends Model
{
    protected $fillable = [
        'event_id',
        'user_id',
        'prompt_type',
        'body',
        'zone_label',
        'is_verified_attendee',
        'fire_count',
        'ice_count',
        'expires_at',
    ];

    protected $casts = [
        'is_verified_attendee' => 'boolean',
        'fire_count' => 'integer',
        'ice_count' => 'integer',
        'expires_at' => 'datetime',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
