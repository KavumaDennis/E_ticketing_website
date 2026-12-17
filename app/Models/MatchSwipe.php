<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A discovery decision. Passing hides a card for this event; liking records intent
 * and creates a match once the other side has liked back. Ending a match does not
 * erase the swipe, but rediscovery is governed by MatchPreference, not by this row.
 */
class MatchSwipe extends Model
{
    protected $fillable = [
        'event_id',
        'user_id',
        'target_type',
        'target_id',
        'action',
    ];

    public const TARGET_USER = 'user';
    public const TARGET_GROUP = 'group';

    public const ACTION_LIKE = 'like';
    public const ACTION_PASS = 'pass';

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}