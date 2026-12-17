<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventMatch extends Model
{
    protected $fillable = [
        'event_id',
        'kind',
        'requester_id',
        'recipient_id',
        'matching_group_id',
        'match_request_id',
        'conversation_id',
        'permanent_conversation_id',
        'status',
        'confirmed_at',
        'ended_at',
        'ended_by',
        'expires_at',
        'meeting_point_name',
        'meeting_point_latitude',
        'meeting_point_longitude',
    ];

    protected $casts = [
        'confirmed_at' => 'datetime',
        'ended_at' => 'datetime',
        'expires_at' => 'datetime',
        'meeting_point_latitude' => 'float',
        'meeting_point_longitude' => 'float',
    ];

    public const KIND_INDIVIDUAL = 'individual';
    public const KIND_GROUP = 'group';

    public const STATUS_INITIATED = 'initiated';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_AWAITING = 'awaiting_confirmation';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_ENDED = 'ended';
    public const STATUS_EXPIRED = 'expired';

    public const OPEN_STATUSES = [
        self::STATUS_INITIATED,
        self::STATUS_ACTIVE,
        self::STATUS_AWAITING,
        self::STATUS_CONFIRMED,
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function recipient()
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    public function group()
    {
        return $this->belongsTo(MatchingGroup::class, 'matching_group_id');
    }

    public function matchRequest()
    {
        return $this->belongsTo(MatchRequest::class, 'match_request_id');
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }

    public function permanentConversation()
    {
        return $this->belongsTo(Conversation::class, 'permanent_conversation_id');
    }

    public function confirmations()
    {
        return $this->hasMany(MatchConfirmation::class);
    }

    public function locationShares()
    {
        return $this->hasMany(MatchLocationShare::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true)
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::STATUS_CONFIRMED;
    }

    /** Everyone who must consent before this match can become permanent. */
    public function participantIds(): array
    {
        if ($this->kind === self::KIND_GROUP) {
            $groupIds = $this->group
                ? $this->group->eligibleMembers()->pluck('user_id')->all()
                : [];

            return array_values(array_unique(array_merge([$this->requester_id], $groupIds)));
        }

        return array_values(array_unique(array_filter([$this->requester_id, $this->recipient_id])));
    }

    public function involves(User $user): bool
    {
        return in_array((int) $user->id, array_map('intval', $this->participantIds()), true);
    }

    public function scopeOpen($query)
    {
        return $query->whereIn('status', self::OPEN_STATUSES)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
    }
}