<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class Event extends Model
{
    use HasFactory;

    protected $fillable = [
        'event_name',
        'category',
        'organizer_id', // foreign key
        'created_by_user_id',
        'location',
        'venue',
        'latitude',
        'longitude',
        'city',
        'country',
        'geohash',
        'event_date',
        'start_time',
        'end_time',
        'description',
        'ticket_instructions',
        'event_image',
        'regular_price',
        'regular_quantity',
        'vip_price',
        'vip_quantity',
        'vvip_price',
        'vvip_quantity',
        'is_boosted',
        'boosted_until',
    ];

    protected $casts = [
        'is_boosted' => 'boolean',
        'boosted_until' => 'datetime',
        'event_date' => 'date',
        'regular_price' => 'integer',
        'vip_price' => 'integer',
        'vvip_price' => 'integer',
        'regular_quantity' => 'integer',
        'vip_quantity' => 'integer',
        'vvip_quantity' => 'integer',
        'latitude' => 'float',
        'longitude' => 'float',
    ];

    // app/Models/Event.php

    public function organizer()
    {
        // Link events.organizer_id → organizers.id
        return $this->belongsTo(Organizer::class, 'organizer_id', 'id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by_user_id', 'id');
    }



    /**
     * Likes relationship
     */
    public function likes()
    {
        return $this->hasMany(Like::class); // ✅ Removed the stray comma
    }

    public function comments()
    {
        return $this->hasMany(EventComment::class)->latest();
    }

    public function rootComments()
    {
        return $this->hasMany(EventComment::class)->whereNull('parent_id')->latest();
    }

    /**
     * Shares relationship — one row per user who shared this event.
     */
    public function shares()
    {
        return $this->belongsToMany(User::class, 'event_shares', 'event_id', 'user_id');
    }

    public function isSharedBy($user = null)
    {
        $user = $user ?? Auth::user();
        if (! $user) {
            return false;
        }

        return $this->shares()->where('users.id', $user->id)->exists();
    }

    /**
     * Check if the event is liked by a specific user
     */
    public function isLikedBy($user)
    {
        if (!$user)
            return false; // ✅ Prevent error for guests
        return $this->likes()->where('user_id', $user->id)->exists();
    }

    // app/Models/Event.php
    public function savedBy()
    {
        return $this->belongsToMany(User::class, 'saved_events', 'event_id', 'user_id');
    }

    public function isSavedBy($user = null)
    {
        $user = $user ?? Auth::user();
        if (!$user)
            return false;

        return $this->savedBy()->where('user_id', $user->id)->exists();
    }

    // One event has many trends
    public function trends()
    {
        return $this->hasMany(Trend::class);
    }

    public function media()
    {
        return $this->hasMany(EventMedia::class)->orderBy('order');
    }

    public function community()
    {
        return $this->hasOne(EventCommunity::class);
    }

    public function pulseSetting()
    {
        return $this->hasOne(EventPulseSetting::class);
    }

    public function pulseMoments()
    {
        return $this->hasMany(PulseMoment::class);
    }

    public function pulseStreams()
    {
        return $this->hasMany(PulseStream::class);
    }

    public function activePulseStreams()
    {
        return $this->hasMany(PulseStream::class)
            ->where('status', PulseStream::STATUS_ACTIVE)
            ->where('moderation_status', '!=', PulseStream::MODERATION_TERMINATED);
    }

    public function recommendations()
    {
        return $this->hasMany(EventRecommendation::class);
    }

    public function marketingCampaign()
    {
        return $this->hasOne(EventMarketingCampaign::class);
    }

    public function creatorAttributions()
    {
        return $this->hasMany(CreatorAttribution::class);
    }

    public function hypeChallenges()
    {
        return $this->hasMany(EventHypeChallenge::class);
    }

    public function mediaKitAssets()
    {
        return $this->hasMany(EventMediaKitAsset::class);
    }

    public function squadDrops()
    {
        return $this->hasMany(EventSquadDrop::class);
    }

    public function getFirstMediaUrlAttribute()
    {
        $first = $this->media->first();
        if ($first) {
            return asset('storage/' . $first->path);
        }
        return $this->event_image ? asset('storage/' . $this->event_image) : asset('default.png');
    }

    /**
     * Enough detail for a notification or a shared event card to render without a second request.
     */
    public function activityPreview(): array
    {
        return [
            'event_id' => (int) $this->id,
            'event_name' => $this->event_name,
            'event_date' => optional($this->event_date)->toDateString(),
            'location' => $this->location,
            'image' => $this->first_media_url,
        ];
    }

    public function getIsVideoAttribute()
    {
        $first = $this->media->first();
        if ($first) {
            return $first->is_video;
        }
        return false;
    }

    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }

    public function ticketPurchases()
    {
        return $this->hasMany(TicketPurchase::class);
    }

    /* ===================== MONETIZATION HELPERS ===================== */

    public function likesCount()
    {
        return $this->likes()->count();
    }

    public function isHot()
    {
        $threshold = config('monetization.boosting.hot_threshold', 50);
        return $this->likesCount() >= $threshold || $this->trendingScore() >= $threshold;
    }

    public function trendingScore()
    {
        // This will be calculated by a service, but we can expose it here
        return app(\App\Services\TrendRankingService::class)->calculateEventScore($this);
    }

    public function getVisibilityScore()
    {
        return app(\App\Services\TrendRankingService::class)->calculateEventScore($this);
    }

    public function isBoostActive()
    {
        return $this->is_boosted && (!$this->boosted_until || $this->boosted_until->isFuture());
    }

    /* ===================== SCOPES ===================== */

    public function scopeWithVisibilityScore($query)
    {
        // Prioritize:
        // 1. Paid Boosts
        // 2. High Likes (Organic Boost)
        // 3. Recency
        return $query->withCount('likes')
            ->orderBy('is_boosted', 'desc')
            ->orderBy('likes_count', 'desc')
            ->orderBy('created_at', 'desc');
    }

    public function scopeUpcoming($query)
    {
        $now = now();

        return $query->where(function ($q) use ($now) {
            $q->whereDate('event_date', '>', $now->toDateString())
                ->orWhere(function ($q) use ($now) {
                    $q->whereDate('event_date', $now->toDateString())
                        ->where(function ($q) use ($now) {
                            $q->whereNull('end_time')
                                ->orWhere('end_time', '>=', $now->format('H:i:s'));
                        });
                });
        });
    }

    public function isUpcoming(): bool
    {
        if (! $this->event_date) {
            return false;
        }

        $eventDate = $this->event_date->toDateString();
        $today = now()->toDateString();

        if ($eventDate > $today) {
            return true;
        }

        if ($eventDate < $today) {
            return false;
        }

        return ! $this->end_time || $this->end_time >= now()->format('H:i:s');
    }

    /**
     * When the doors open. event_date is a date and start_time a bare time, so
     * this is also the instant a community flips from Upcoming to Live.
     */
    public function startsAt(): ?Carbon
    {
        if (! $this->event_date) {
            return null;
        }

        $day = $this->event_date->toDateString();
        $start = $this->eventTime($this->start_time);

        return $start !== null
            ? Carbon::parse($day.' '.$start)
            : Carbon::parse($day.' 00:00:00');
    }

    /**
     * Event Matching closes when the event does. end_time is nullable and the time
     * columns are plain strings, so fall back to start + 6h, then to the end of the day.
     */
    public function matchingEndsAt(): ?Carbon
    {
        if (! $this->event_date) {
            return null;
        }

        $day = $this->event_date->toDateString();
        $start = $this->eventTime($this->start_time);
        $end = $this->eventTime($this->end_time);

        if ($end !== null) {
            $at = Carbon::parse($day.' '.$end);

            // An end before the start means the event runs past midnight.
            if ($start !== null && $end < $start) {
                $at->addDay();
            }

            return $at;
        }

        if ($start !== null) {
            return Carbon::parse($day.' '.$start)->addHours(6);
        }

        return Carbon::parse($day.' 23:59:59');
    }

    public function matchingIsActive(): bool
    {
        $ends = $this->matchingEndsAt();

        return $ends !== null && now()->lessThanOrEqualTo($ends);
    }

    /** Doors open a day early and staff may still scan late arrivals for half a day. */
    public function checkInWindowOpen(): bool
    {
        $ends = $this->matchingEndsAt();

        if ($ends === null) {
            return false;
        }

        $opens = Carbon::parse($this->event_date->toDateString().' 00:00:00')->subDay();

        return now()->greaterThanOrEqualTo($opens) && now()->lessThanOrEqualTo($ends->copy()->addHours(12));
    }

    private function eventTime(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->format('H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    public function scopeOrganizedBy($query, $user)
    {
        return $query->whereHas('organizer', function ($q) use ($user) {
            $q->where('user_id', $user->id);
        });
    }

    public function isSoldOut()
    {
        $sold = $this->soldTicketCount();
        $total = ($this->regular_quantity ?? 0) + ($this->vip_quantity ?? 0) + ($this->vvip_quantity ?? 0);

        if ($total === 0) {
            return false;
        }

        return $sold >= $total;
    }

    /**
     * Count paid tickets sold across all tiers (excluding transfer-reassigned duplicates).
     */
    public function soldTicketCount(?string $tier = null): int
    {
        $query = $this->ticketPurchases()
            ->where('status', 'paid')
            ->where('quantity', '>', 0);

        if ($tier !== null) {
            $tier = strtolower($tier);
            $purchases = $query->get(['ticket_type', 'quantity', 'ticket_breakdown']);
            $sum = 0;

            foreach ($purchases as $purchase) {
                $breakdown = is_array($purchase->ticket_breakdown) ? $purchase->ticket_breakdown : null;
                if ($breakdown && array_key_exists($tier, $breakdown)) {
                    $line = $breakdown[$tier];
                    $sum += is_array($line) ? (int) ($line['quantity'] ?? 0) : (int) $line;
                } elseif (! $breakdown && strtolower((string) $purchase->ticket_type) === $tier) {
                    $sum += (int) $purchase->quantity;
                }
            }

            return $sum;
        }

        return (int) $query->sum('quantity');
    }

    /**
     * Whether a ticket tier is configured and offered on this event.
     * Regular is always offered unless explicitly capped at 0 with no price;
     * VIP / VVIP require either a positive price or positive configured capacity.
     */
    public function isTierConfigured(string $tier): bool
    {
        $tier = strtolower($tier);
        if (! in_array($tier, ['regular', 'vip', 'vvip'], true)) {
            return false;
        }

        $price = $this->{$tier.'_price'};
        $capacity = $this->{$tier.'_quantity'};

        if ($tier === 'regular') {
            if ($capacity !== null && (int) $capacity <= 0) {
                return false;
            }
            // If regular was explicitly left unconfigured (null price & null quantity)
            // while VIP or VVIP IS configured, do not expose unlimited free Regular tickets.
            if ($price === null && $capacity === null) {
                $otherConfigured = ($this->vip_price !== null && (float) $this->vip_price > 0)
                    || ($this->vip_quantity !== null && (int) $this->vip_quantity > 0)
                    || ($this->vvip_price !== null && (float) $this->vvip_price > 0)
                    || ($this->vvip_quantity !== null && (int) $this->vvip_quantity > 0);
                if ($otherConfigured) {
                    return false;
                }
            }

            return true;
        }

        $hasPrice = $price !== null && (float) $price > 0;
        $hasCapacity = $capacity !== null && (int) $capacity > 0;

        if (! $hasPrice && ! $hasCapacity) {
            return false;
        }

        if ($capacity !== null && (int) $capacity <= 0) {
            return false;
        }

        return true;
    }

    /**
     * Count tickets currently held by recent pending checkouts (default 15 min)
     * so concurrent buyers cannot oversell limited tiers.
     */
    public function pendingHeldTicketCount(string $tier, int $holdMinutes = 15): int
    {
        $tier = strtolower($tier);
        $cutoff = now()->subMinutes($holdMinutes);

        $rows = TicketPurchase::where('event_id', $this->id)
            ->where('status', 'pending')
            ->where('created_at', '>=', $cutoff)
            ->get(['ticket_type', 'quantity', 'ticket_breakdown']);

        $sum = 0;
        foreach ($rows as $row) {
            $breakdown = $row->ticket_breakdown;
            if (is_array($breakdown) && ! empty($breakdown)) {
                foreach ($breakdown as $k => $line) {
                    if (strtolower((string) $k) === $tier) {
                        $sum += is_array($line) ? (int) ($line['quantity'] ?? 0) : (int) $line;
                    }
                }
            } elseif (strtolower((string) $row->ticket_type) === $tier) {
                $sum += (int) $row->quantity;
            }
        }

        return $sum;
    }

    /**
     * Remaining tickets for a tier, or null if the tier has unlimited capacity.
     */
    public function remainingTicketsForTier(string $tier, bool $includePendingHolds = false): ?int
    {
        $tier = strtolower($tier);
        $capacity = $this->{$tier.'_quantity'};

        if ($capacity === null || (int) $capacity <= 0) {
            return $this->isTierConfigured($tier) ? null : 0;
        }

        $used = $this->soldTicketCount($tier)
            + ($includePendingHolds ? $this->pendingHeldTicketCount($tier) : 0);

        return max(0, (int) $capacity - $used);
    }

    public function waitlist()
    {
        return $this->hasMany(Waitlist::class);
    }

    public function isWaitlistedBy(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $this->waitlist()->where('user_id', $user->id)->exists();
    }

    public function views()
    {
        return $this->hasMany(EventView::class);
    }
}

