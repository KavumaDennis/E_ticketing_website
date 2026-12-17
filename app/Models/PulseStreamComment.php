<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PulseStreamComment extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'stream_id',
        'event_id',
        'user_id',
        'body',
        'moderation_status',
    ];

    public function stream()
    {
        return $this->belongsTo(PulseStream::class, 'stream_id');
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
