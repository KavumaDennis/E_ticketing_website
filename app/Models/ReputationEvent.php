<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReputationEvent extends Model
{
    protected $fillable = [
        'user_id',
        'actor_id',
        'event',
        'subject_type',
        'subject_id',
        'points',
        'score_after',
        'metadata',
    ];

    protected $casts = [
        'points' => 'integer',
        'score_after' => 'integer',
        'metadata' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * Polymorphic subject this reputation event refers to.
     */
    public function subject()
    {
        return $this->morphTo();
    }
}
