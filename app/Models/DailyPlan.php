<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyPlan extends Model
{
    protected $fillable = [
        'user_id',
        'title',
        'subtitle',
        'description',
        'location',
        'starts_at',
        'kind',
        'event_id',
        'place_id',
        'visibility',
        'hidden',
        'sort_order',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'hidden' => 'boolean',
        'sort_order' => 'integer',
    ];

    public const VISIBILITIES = ['public', 'followers', 'private', 'only_me'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function place()
    {
        return $this->belongsTo(Place::class);
    }

    public function invitations()
    {
        return $this->hasMany(DailyPlanInvitation::class, 'daily_plan_id');
    }

    /**
     * Plans are shared by invitation, so an invited friend sees the plan even when its
     * visibility is only_me or private. Everyone else still goes through visibility.
     */
    public function visibleTo(User $viewer): bool
    {
        if ((int) $this->user_id === (int) $viewer->id) {
            return true;
        }

        if ($this->invitations()->where('user_id', $viewer->id)->whereIn('status', ['pending', 'accepted'])->exists()) {
            return true;
        }

        if ($this->visibility === 'public') {
            return true;
        }

        return $this->visibility === 'followers'
            && UserFollow::where('follower_id', $viewer->id)->where('following_id', $this->user_id)->exists();
    }
}
