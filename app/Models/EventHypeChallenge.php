<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventHypeChallenge extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_ENDED = 'ended';

    protected $fillable = [
        'event_id',
        'created_by_user_id',
        'title',
        'description',
        'hashtag',
        'prize_summary',
        'reward_tokens',
        'reward_cash_ugx',
        'free_ticket_tier',
        'starts_at',
        'ends_at',
        'status',
    ];

    protected $casts = [
        'reward_tokens' => 'integer',
        'reward_cash_ugx' => 'float',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function entries()
    {
        return $this->hasMany(EventChallengeEntry::class, 'challenge_id');
    }
}
