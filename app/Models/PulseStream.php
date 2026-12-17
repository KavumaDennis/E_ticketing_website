<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class PulseStream extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_ENDED = 'ended';
    public const STATUS_FAILED = 'failed';

    public const MODERATION_APPROVED = 'approved';
    public const MODERATION_FLAGGED = 'flagged';
    public const MODERATION_TERMINATED = 'terminated';

    protected $fillable = [
        'uuid',
        'event_id',
        'user_id',
        'title',
        'description',
        'status',
        'provider',
        'provider_room_name',
        'provider_stream_id',
        'provider_egress_id',
        'playback_url',
        'replay_url',
        'thumbnail_url',
        'allow_replay',
        'is_sensitive',
        'moderation_status',
        'moderated_by',
        'moderation_reason',
        'viewer_count',
        'peak_viewer_count',
        'reactions_count',
        'comments_count',
        'shares_count',
        'started_at',
        'ended_at',
        'last_heartbeat_at',
        'failure_reason',
        'metadata',
    ];

    protected $casts = [
        'allow_replay' => 'boolean',
        'is_sensitive' => 'boolean',
        'viewer_count' => 'integer',
        'peak_viewer_count' => 'integer',
        'reactions_count' => 'integer',
        'comments_count' => 'integer',
        'shares_count' => 'integer',
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'last_heartbeat_at' => 'datetime',
        'metadata' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (PulseStream $stream) {
            if (! $stream->uuid) {
                $stream->uuid = (string) Str::uuid();
            }
            if (! $stream->provider_room_name) {
                $stream->provider_room_name = sprintf('pulse_e%d_%s', $stream->event_id, str_replace('-', '', $stream->uuid));
            }
        });
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function viewers()
    {
        return $this->hasMany(PulseStreamViewer::class, 'stream_id');
    }

    public function comments()
    {
        return $this->hasMany(PulseStreamComment::class, 'stream_id');
    }

    public function reactions()
    {
        return $this->hasMany(PulseStreamReaction::class, 'stream_id');
    }

    public function scopeActive($query)
    {
        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->where('moderation_status', '!=', self::MODERATION_TERMINATED);
    }

    public function scopeReplayable($query)
    {
        return $query
            ->where('status', self::STATUS_ENDED)
            ->where('allow_replay', true)
            ->whereNotNull('replay_url')
            ->where('moderation_status', '!=', self::MODERATION_TERMINATED);
    }

    public function isLive(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->moderation_status !== self::MODERATION_TERMINATED;
    }

    public function durationSeconds(): int
    {
        if (! $this->started_at) {
            return 0;
        }

        $end = $this->ended_at ?? now();

        return max(0, (int) $this->started_at->diffInSeconds($end, false));
    }
}
