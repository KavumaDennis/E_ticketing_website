<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrganizerAward extends Model
{
    protected $fillable = [
        'organizer_id',
        'event_id',
        'user_id',
        'awarded_by',
        'title',
        'note',
        'achievement_key',
        'tokens',
        'reputation',
    ];

    protected $casts = [
        'tokens' => 'integer',
        'reputation' => 'integer',
    ];

    public function organizer()
    {
        return $this->belongsTo(Organizer::class);
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function awardedBy()
    {
        return $this->belongsTo(User::class, 'awarded_by');
    }
}
