<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConversationParticipant extends Model
{
    protected $fillable = [
        'conversation_id',
        'user_id',
        'role',
        'joined_at',
        'banned_at',
        'ban_reason',
        'cleared_at',
        'deleted_at',
        'muted_until',
        'archived_at',
        'pinned_at',
        'last_delivered_at',
    ];

    protected $casts = [
        'joined_at' => 'datetime',
        'banned_at' => 'datetime',
        'cleared_at' => 'datetime',
        'deleted_at' => 'datetime',
        'muted_until' => 'datetime',
        'archived_at' => 'datetime',
        'pinned_at' => 'datetime',
        'last_delivered_at' => 'datetime',
    ];

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
