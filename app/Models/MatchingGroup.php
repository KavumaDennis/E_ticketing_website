<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MatchingGroup extends Model
{
    protected $fillable = [
        'event_id',
        'created_by',
        'name',
        'note',
        'max_members',
        'status',
        'expires_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'max_members' => 'integer',
    ];

    public const STATUS_OPEN = 'open';
    public const STATUS_CLOSED = 'closed';
    public const STATUS_EXPIRED = 'expired';

    public const MIN_MEMBERS = 2;
    public const MAX_MEMBERS = 12;

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function members()
    {
        return $this->hasMany(MatchingGroupMember::class);
    }

    public function invitations()
    {
        return $this->hasMany(MatchingGroupInvitation::class);
    }

    /** Accepted members who have personally consented to be matched as this group. */
    public function eligibleMembers()
    {
        return $this->members()
            ->where('status', MatchingGroupMember::STATUS_ACCEPTED)
            ->whereNotNull('consented_at')
            ->whereHas('user.matchAvailabilities', function ($q) {
                $q->where('event_id', $this->event_id)->discoverable();
            });
    }

    public function acceptedMembers()
    {
        return $this->members()->where('status', MatchingGroupMember::STATUS_ACCEPTED);
    }

    /**
     * A group is only discoverable when every accepted member is independently
     * eligible. One incomplete member makes the whole group incomplete.
     */
    public function isFullyEligible(): bool
    {
        if ($this->status !== self::STATUS_OPEN) {
            return false;
        }

        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return false;
        }

        $accepted = $this->acceptedMembers()->pluck('user_id');

        if ($accepted->count() < self::MIN_MEMBERS) {
            return false;
        }

        return $this->eligibleMembers()->pluck('user_id')->sort()->values()->all()
            === $accepted->sort()->values()->all();
    }

    public function isMember(User $user): bool
    {
        return $this->members()
            ->where('user_id', $user->id)
            ->where('status', MatchingGroupMember::STATUS_ACCEPTED)
            ->exists();
    }

    public function scopeDiscoverable($query)
    {
        return $query->where('status', self::STATUS_OPEN)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
    }
}