<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An event's community: the membership policy and lifecycle around the existing
 * group conversation. The conversation holds the chat; this row holds the rules.
 */
class EventCommunity extends Model
{
    protected $fillable = [
        'event_id',
        'conversation_id',
        'is_enabled',
        'open_at',
        'close_at',
        'archived_at',
        'announcement_only',
        'eligible_ticket_types',
        'settings',
        'created_by',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'announcement_only' => 'boolean',
        'open_at' => 'datetime',
        'close_at' => 'datetime',
        'archived_at' => 'datetime',
        'eligible_ticket_types' => 'array',
        'settings' => 'array',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function moderationActions()
    {
        return $this->hasMany(CommunityModerationAction::class, 'community_id');
    }

    public function name(): string
    {
        $event = $this->relationLoaded('event') ? $this->event : $this->event()->first();

        return $event?->event_name ? $event->event_name.' Community' : 'Event community';
    }

    /** Every paid tier is allowed when the organiser has not restricted the list. */
    public function allowsTicketType(?string $type): bool
    {
        $allowed = $this->eligible_ticket_types;

        if (empty($allowed)) {
            return true;
        }

        return $type !== null && in_array(strtolower($type), array_map('strtolower', $allowed), true);
    }

    /** Community state as the app labels it: upcoming | live | ended. */
    public function status(): string
    {
        if ($this->archived_at !== null) {
            return 'ended';
        }

        $event = $this->event;

        if ($event === null) {
            return 'ended';
        }

        if (! $event->isUpcoming()) {
            return 'ended';
        }

        // "Live" means the event is today and has started, until matching closes.
        $start = $event->startsAt();

        if ($start !== null && now()->greaterThanOrEqualTo($start)) {
            return 'live';
        }

        return 'upcoming';
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null || $this->status() === 'ended';
    }

    /**
     * The membership window. An explicit close_at wins; otherwise the community
     * stays open while the event is upcoming/live and closes once it has ended.
     */
    public function isWithinAccessWindow(): bool
    {
        if ($this->archived_at !== null) {
            return false;
        }

        if ($this->open_at !== null && now()->lessThan($this->open_at)) {
            return false;
        }

        if ($this->close_at !== null) {
            return now()->lessThanOrEqualTo($this->close_at);
        }

        return ! $this->isArchived();
    }

    /** Read-only after close: history stays, new messages do not. */
    public function isReadOnly(): bool
    {
        return $this->isArchived() || ! $this->isWithinAccessWindow();
    }
}
