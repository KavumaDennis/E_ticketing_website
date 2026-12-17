<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Place extends Model
{
    protected $fillable = [
        'name',
        'category',
        'area',
        'address',
        'latitude',
        'longitude',
        'photo_url',
        'description',
        'trending',
        'claimed',
        'claimed_by',
    ];

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
        'trending' => 'boolean',
        'claimed' => 'boolean',
    ];

    public function claims()
    {
        return $this->hasMany(VenueClaim::class);
    }

    public function dailyPlans()
    {
        return $this->hasMany(DailyPlan::class);
    }
}
