<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventChallengeEntry extends Model
{
    protected $fillable = [
        'challenge_id',
        'user_id',
        'trend_id',
        'postcard_id',
        'is_winner',
        'winner_rank',
        'rewarded_at',
    ];

    protected $casts = [
        'is_winner' => 'boolean',
        'winner_rank' => 'integer',
        'rewarded_at' => 'datetime',
    ];

    public function challenge()
    {
        return $this->belongsTo(EventHypeChallenge::class, 'challenge_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function trend()
    {
        return $this->belongsTo(Trend::class);
    }

    public function postcard()
    {
        return $this->belongsTo(Postcard::class);
    }
}
