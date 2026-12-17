<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row per reward-rule decision, used for caps and cooldowns. */
class RewardAward extends Model
{
    protected $fillable = [
        'user_id',
        'rule_key',
        'subject_type',
        'subject_id',
        'tokens',
        'reputation',
        'idempotency_key',
        'metadata',
    ];

    protected $casts = [
        'tokens' => 'integer',
        'reputation' => 'integer',
        'metadata' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function subject()
    {
        return $this->morphTo();
    }
}
