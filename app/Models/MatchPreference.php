<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Account-wide matching preferences. Per-event opt-in still lives on
 * match_availabilities; this is the master switch the settings screen persists.
 */
class MatchPreference extends Model
{
    protected $fillable = [
        'user_id',
        'enabled',
        'show_groups',
        'gender_preference',
        'rediscover_after_end',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'show_groups' => 'boolean',
        'rediscover_after_end' => 'boolean',
    ];

    public const GENDER_PREFERENCES = ['no_preference', 'women', 'men', 'non_binary'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function forUser(User $user): self
    {
        // Defaults are passed explicitly: firstOrCreate does not reload column defaults,
        // so a freshly created row would otherwise cast null to false and disable matching.
        return static::firstOrCreate(['user_id' => $user->id], [
            'enabled' => true,
            'show_groups' => true,
            'rediscover_after_end' => true,
        ]);
    }
}