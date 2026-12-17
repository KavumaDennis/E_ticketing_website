<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * The per-event matching opt-in. Reaching STATUS_AVAILABLE requires a verified
 * check-in and a captured event photo/video; nothing else puts a card in discovery.
 */
class MatchAvailability extends Model
{
    protected $fillable = [
        'event_id',
        'user_id',
        'party_type',
        'note',
        'gender_preference',
        'attendance_verified_at',
        'interests',
        'media_path',
        'media_type',
        'media_duration_seconds',
        'media_captured_at',
        'media_expires_at',
        'onboarding_completed_at',
        'status',
        'expires_at',
    ];

    protected $casts = [
        'interests' => 'array',
        'attendance_verified_at' => 'datetime',
        'media_captured_at' => 'datetime',
        'media_expires_at' => 'datetime',
        'onboarding_completed_at' => 'datetime',
        'expires_at' => 'datetime',
        'media_duration_seconds' => 'integer',
    ];

    public const PARTY_TYPES = ['solo', 'group'];

    public const STATUS_INCOMPLETE = 'incomplete';
    public const STATUS_AVAILABLE = 'available';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_WITHDRAWN = 'withdrawn';

    public const MEDIA_TYPES = ['image', 'video'];

    /** Shared interests are computed from this fixed vocabulary so two cards can overlap. */
    public const INTERESTS = [
        'music', 'art', 'food', 'tech', 'sports', 'fashion', 'film', 'books',
        'travel', 'gaming', 'dance', 'photography', 'business', 'fitness',
        'nightlife', 'culture',
    ];

    public const MAX_VIDEO_SECONDS = 15;

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function hasMedia(): bool
    {
        return $this->media_path !== null
            && $this->media_captured_at !== null
            && ($this->media_expires_at === null || $this->media_expires_at->isFuture());
    }

    public function isDiscoverable(): bool
    {
        return $this->status === self::STATUS_AVAILABLE
            && $this->attendance_verified_at !== null
            && $this->onboarding_completed_at !== null
            && $this->hasMedia()
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function scopeDiscoverable($query)
    {
        return $query->where('status', self::STATUS_AVAILABLE)
            ->whereNotNull('attendance_verified_at')
            ->whereNotNull('onboarding_completed_at')
            ->whereNotNull('media_path')
            ->where(function ($q) {
                $q->whereNull('media_expires_at')->orWhere('media_expires_at', '>', now());
            })
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
    }

    /**
     * Recompute the lifecycle state from what actually exists. Called after every
     * onboarding mutation and by the event-end sweep, so the column can never claim
     * eligibility the media or the attendance no longer supports.
     */
    public function refreshStatus(): self
    {
        if ($this->status === self::STATUS_WITHDRAWN) {
            return $this;
        }

        $event = $this->event;
        $expired = ($this->expires_at !== null && $this->expires_at->isPast())
            || ($event !== null && ! $event->matchingIsActive());

        if ($expired) {
            $this->status = self::STATUS_EXPIRED;
            $this->save();

            return $this;
        }

        $complete = $this->attendance_verified_at !== null
            && $this->hasMedia()
            && $this->onboarding_completed_at !== null;

        $this->status = $complete ? self::STATUS_AVAILABLE : self::STATUS_INCOMPLETE;
        $this->save();

        return $this;
    }

    /**
     * Drop the stored capture and every column that advertises it. Leaves the model
     * unsaved so the caller can persist the new lifecycle state in the same write.
     */
    public function forgetMedia(): self
    {
        if ($this->media_path !== null) {
            Storage::disk('local')->delete($this->media_path);
        }

        $this->media_path = null;
        $this->media_type = null;
        $this->media_duration_seconds = null;
        $this->media_captured_at = null;
        $this->media_expires_at = null;

        return $this;
    }

    /** Matching media lives only as long as the event, plus a short grace for the chat. */
    public static function mediaExpiryFor(Event $event): Carbon
    {
        $ends = $event->matchingEndsAt() ?? now()->addDay();

        return $ends->copy()->addHours(24);
    }
}