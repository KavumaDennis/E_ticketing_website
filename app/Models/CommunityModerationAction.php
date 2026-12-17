<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommunityModerationAction extends Model
{
    public const REMOVE_MEMBER = 'remove_member';
    public const BAN_MEMBER = 'ban_member';
    public const UNBAN_MEMBER = 'unban_member';
    public const REMOVE_MESSAGE = 'remove_message';
    public const DISMISS_REPORT = 'dismiss_report';
    public const RESTRICT_MEDIA = 'restrict_media';

    protected $fillable = [
        'community_id',
        'actor_id',
        'target_user_id',
        'message_id',
        'action',
        'reason',
        'metadata',
    ];

    protected $casts = [
        'metadata' => 'array',
    ];

    public function community()
    {
        return $this->belongsTo(EventCommunity::class, 'community_id');
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function targetUser()
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }

    public function message()
    {
        return $this->belongsTo(Message::class);
    }
}
