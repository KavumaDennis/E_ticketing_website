<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PulseMomentReaction extends Model
{
    public const ALLOWED_REACTIONS = ['heart', '🔥', '👏', '😍', '🎉', '😮'];

    protected $fillable = [
        'moment_id',
        'user_id',
        'reaction',
    ];

    public function moment()
    {
        return $this->belongsTo(PulseMoment::class, 'moment_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
