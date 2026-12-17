<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PulseStreamViewer extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'stream_id',
        'user_id',
        'session_key',
        'joined_at',
        'last_seen_at',
        'left_at',
    ];

    protected $casts = [
        'joined_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'left_at' => 'datetime',
    ];

    public function stream()
    {
        return $this->belongsTo(PulseStream::class, 'stream_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
