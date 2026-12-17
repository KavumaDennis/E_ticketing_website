<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReputationLevel extends Model
{
    protected $fillable = [
        'key',
        'name',
        'min_score',
        'color',
        'icon',
        'sort_order',
    ];

    protected $casts = [
        'min_score' => 'integer',
    ];

    public function scopeOrdered($query)
    {
        return $query->orderBy('min_score')->orderBy('sort_order');
    }

    /** The highest configured level whose threshold the score has reached. */
    public static function forScore(int $score): ?self
    {
        return static::query()
            ->where('min_score', '<=', $score)
            ->orderByDesc('min_score')
            ->orderByDesc('sort_order')
            ->first();
    }

    public static function nextAfter(int $score): ?self
    {
        return static::query()
            ->where('min_score', '>', $score)
            ->orderBy('min_score')
            ->first();
    }
}
