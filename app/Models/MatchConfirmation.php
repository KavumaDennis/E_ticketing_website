<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MatchConfirmation extends Model
{
    protected $fillable = [
        'event_match_id',
        'user_id',
        'confirmed_at',
    ];

    protected $casts = [
        'confirmed_at' => 'datetime',
    ];

    public function match()
    {
        return $this->belongsTo(EventMatch::class, 'event_match_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}