<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MatchingGroupMember extends Model
{
    protected $fillable = [
        'matching_group_id',
        'user_id',
        'role',
        'status',
        'consented_at',
        'joined_at',
    ];

    protected $casts = [
        'consented_at' => 'datetime',
        'joined_at' => 'datetime',
    ];

    public const ROLE_OWNER = 'owner';
    public const ROLE_MEMBER = 'member';

    public const STATUS_INVITED = 'invited';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_REMOVED = 'removed';

    public function group()
    {
        return $this->belongsTo(MatchingGroup::class, 'matching_group_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}