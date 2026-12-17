<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReminderPreference extends Model
{
    protected $fillable = [
        'user_id',
        'enabled',
        'count',
        'start_hour',
        'end_hour',
        'sound_enabled',
        'timezone',
        'quiet_hours_enabled',
        'quiet_start_hour',
        'quiet_end_hour',
        'permission_status',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'count' => 'integer',
        'start_hour' => 'integer',
        'end_hour' => 'integer',
        'sound_enabled' => 'boolean',
        'quiet_hours_enabled' => 'boolean',
        'quiet_start_hour' => 'integer',
        'quiet_end_hour' => 'integer',
    ];

    public const ALLOWED_COUNTS = [2, 3, 5, 7, 10, 12];

    public const DEFAULT_TIMEZONE = 'Africa/Kampala';

    public const PERMISSION_STATUSES = ['unknown', 'granted', 'denied'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
