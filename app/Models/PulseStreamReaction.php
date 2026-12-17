<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PulseStreamReaction extends Model
{
    public const ALLOWED_EMOJIS = ['❤️', '🔥', '👏', '🎉', '😍', '🙌'];

    public $timestamps = false;

    protected $fillable = [
        'stream_id',
        'event_id',
        'user_id',
        'emoji',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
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
