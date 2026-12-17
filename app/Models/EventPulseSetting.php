<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventPulseSetting extends Model
{
    public const STATUS_UPCOMING = 'upcoming';
    public const STATUS_LIVE = 'live';
    public const STATUS_ENDED = 'ended';
    public const STATUS_ARCHIVED = 'archived';

    public const POLICY_VERIFIED_ATTENDEES = 'verified_attendees';
    public const POLICY_TICKET_HOLDERS = 'ticket_holders';
    public const POLICY_ORGANIZER_ONLY = 'organizer_only';
    public const POLICY_OPEN = 'open';
    public const POLICY_PUBLIC = 'public';

    protected $fillable = [
        'event_id',
        'is_enabled',
        'status_override',
        'live_starts_at',
        'live_ends_at',
        'broadcast_policy',
        'moment_upload_policy',
        'viewing_policy',
        'max_concurrent_streams',
        'allow_replays',
        'archive_moments_visible',
        'require_age_confirmation',
        'archived_at',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'live_starts_at' => 'datetime',
        'live_ends_at' => 'datetime',
        'max_concurrent_streams' => 'integer',
        'allow_replays' => 'boolean',
        'archive_moments_visible' => 'boolean',
        'require_age_confirmation' => 'boolean',
        'archived_at' => 'datetime',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }
}
