<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VibeFlashDrop extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_ENDED = 'ended';
    public const STATUS_EXHAUSTED = 'exhausted';

    protected $fillable = [
        'event_id',
        'organizer_id',
        'title',
        'perk_type',
        'discount_percent',
        'max_claims',
        'claims_count',
        'radius_km',
        'status',
        'starts_at',
        'expires_at',
    ];

    protected $casts = [
        'discount_percent' => 'integer',
        'max_claims' => 'integer',
        'claims_count' => 'integer',
        'radius_km' => 'float',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function organizer()
    {
        return $this->belongsTo(Organizer::class);
    }

    public function claims()
    {
        return $this->hasMany(VibeFlashDropClaim::class, 'drop_id');
    }
}
