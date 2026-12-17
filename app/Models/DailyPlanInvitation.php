<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyPlanInvitation extends Model
{
    public const STATUSES = ['pending', 'accepted', 'declined', 'cancelled'];

    protected $fillable = [
        'daily_plan_id',
        'user_id',
        'invited_by',
        'status',
    ];

    protected $casts = [
        'daily_plan_id' => 'integer',
        'user_id' => 'integer',
        'invited_by' => 'integer',
    ];

    public function plan()
    {
        return $this->belongsTo(DailyPlan::class, 'daily_plan_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function inviter()
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
