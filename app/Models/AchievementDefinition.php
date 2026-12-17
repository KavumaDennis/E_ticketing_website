<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AchievementDefinition extends Model
{
    protected $fillable = [
        'key',
        'name',
        'description',
        'category',
        'criteria_type',
        'criteria_params',
        'artwork',
        'reputation_points',
        'tokens',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'criteria_params' => 'array',
        'is_active' => 'boolean',
        'reputation_points' => 'integer',
        'tokens' => 'integer',
    ];

    public function unlocks()
    {
        return $this->hasMany(UserAchievement::class, 'achievement_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function param(string $key, mixed $default = null): mixed
    {
        return $this->criteria_params[$key] ?? $default;
    }
}
