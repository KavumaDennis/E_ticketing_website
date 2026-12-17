<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventSquadDrop extends Model
{
    public const STATUS_OPEN = 'open';
    public const STATUS_UNLOCKED = 'unlocked';
    public const STATUS_EXPIRED = 'expired';

    public const VISIBILITY_OPEN_CREW = 'open_crew';
    public const VISIBILITY_FRIENDS_ONLY = 'friends_only';

    protected $fillable = [
        'code',
        'event_id',
        'leader_user_id',
        'name',
        'visibility',
        'target_size',
        'current_paid_count',
        'perk_type',
        'perk_tokens_per_member',
        'organizer_perk_label',
        'conversation_id',
        'status',
        'expires_at',
        'unlocked_at',
        'full_checkin_bonus_awarded_at',
    ];

    protected $casts = [
        'target_size' => 'integer',
        'current_paid_count' => 'integer',
        'perk_tokens_per_member' => 'integer',
        'conversation_id' => 'integer',
        'expires_at' => 'datetime',
        'unlocked_at' => 'datetime',
        'full_checkin_bonus_awarded_at' => 'datetime',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function leader()
    {
        return $this->belongsTo(User::class, 'leader_user_id');
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function members()
    {
        return $this->hasMany(EventSquadMember::class, 'squad_drop_id');
    }

    public function isExpired(): bool
    {
        return $this->status === self::STATUS_EXPIRED
            || ($this->expires_at !== null && $this->expires_at->isPast() && $this->status === self::STATUS_OPEN);
    }
}
