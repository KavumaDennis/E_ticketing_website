<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VibeFlashDropClaim extends Model
{
    protected $fillable = [
        'drop_id',
        'user_id',
        'claim_code',
        'claimed_at',
        'redeemed_at',
    ];

    protected $casts = [
        'claimed_at' => 'datetime',
        'redeemed_at' => 'datetime',
    ];

    public function drop()
    {
        return $this->belongsTo(VibeFlashDrop::class, 'drop_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
