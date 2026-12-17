<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VibePollOption extends Model
{
    protected $fillable = [
        'poll_id',
        'event_id',
        'label',
        'votes_count',
    ];

    protected $casts = [
        'votes_count' => 'integer',
    ];

    public function poll()
    {
        return $this->belongsTo(VibePoll::class, 'poll_id');
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }
}
