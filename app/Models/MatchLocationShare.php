<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One participant's location-sharing consent and last position for a match.
 *
 * Coordinates are only ever released when every participant's row is ACTIVE, so a
 * single pending or paused row hides the whole group's positions. Nothing here is
 * copied into notifications, public profiles or feeds.
 */
class MatchLocationShare extends Model
{
    protected $fillable = [
        'event_match_id',
        'user_id',
        'status',
        'consented_at',
        'latitude',
        'longitude',
        'accuracy_metres',
        'heading_degrees',
        'shared_at',
        'expires_at',
    ];

    protected $casts = [
        'consented_at' => 'datetime',
        'shared_at' => 'datetime',
        'expires_at' => 'datetime',
        'latitude' => 'float',
        'longitude' => 'float',
        'accuracy_metres' => 'float',
        'heading_degrees' => 'float',
    ];

    public const STATUS_REQUESTED = 'requested';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_STOPPED = 'stopped';

    public function match()
    {
        return $this->belongsTo(EventMatch::class, 'event_match_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function hasPosition(): bool
    {
        return $this->latitude !== null && $this->longitude !== null && $this->shared_at !== null;
    }

    /** Great-circle distance in metres, or null when either position is missing. */
    public static function distanceMetres(float $latA, float $lngA, float $latB, float $lngB): float
    {
        $earth = 6371000.0;
        $dLat = deg2rad($latB - $latA);
        $dLng = deg2rad($lngB - $lngA);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($latA)) * cos(deg2rad($latB)) * sin($dLng / 2) ** 2;

        return $earth * 2 * atan2(sqrt($a), sqrt(max(0.0, 1 - $a)));
    }

    /** Initial bearing in degrees clockwise from true north, for the meetup beam. */
    public static function bearingDegrees(float $latA, float $lngA, float $latB, float $lngB): float
    {
        $latA = deg2rad($latA);
        $latB = deg2rad($latB);
        $dLng = deg2rad($lngB - $lngA);

        $y = sin($dLng) * cos($latB);
        $x = cos($latA) * sin($latB) - sin($latA) * cos($latB) * cos($dLng);

        return fmod(rad2deg(atan2($y, $x)) + 360.0, 360.0);
    }
}