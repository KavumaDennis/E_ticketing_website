<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VibeHeatSnapshot extends Model
{
    public const TIER_ON_FIRE = 'on_fire';
    public const TIER_HEATING_UP = 'heating_up';
    public const TIER_CHILL = 'chill';
    public const TIER_COLD = 'cold';

    protected $fillable = [
        'entity_type',
        'entity_id',
        'latitude',
        'longitude',
        'city',
        'country',
        'geohash',
        'vibe_score',
        'tier',
        'trend_velocity',
        'active_streams_count',
        'recent_moments_count',
        'recent_checkins_count',
        'recent_sales_count',
        'presence_count',
        'computed_at',
    ];

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
        'vibe_score' => 'integer',
        'active_streams_count' => 'integer',
        'recent_moments_count' => 'integer',
        'recent_checkins_count' => 'integer',
        'recent_sales_count' => 'integer',
        'presence_count' => 'integer',
        'computed_at' => 'datetime',
    ];
}
