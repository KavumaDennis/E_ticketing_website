<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RewardRule extends Model
{
    protected $fillable = [
        'key',
        'name',
        'category',
        'tokens',
        'reputation',
        'condition_type',
        'condition_params',
        'is_repeatable',
        'cooldown_hours',
        'daily_cap',
        'max_per_user',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'condition_params' => 'array',
        'is_repeatable' => 'boolean',
        'is_active' => 'boolean',
        'tokens' => 'integer',
        'reputation' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function param(string $key, mixed $default = null): mixed
    {
        return $this->condition_params[$key] ?? $default;
    }
}
