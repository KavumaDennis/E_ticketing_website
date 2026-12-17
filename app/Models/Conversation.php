<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Conversation extends Model
{
    protected $fillable = ['is_group', 'name', 'event_id', 'match_id'];

    protected $casts = [
        'is_group' => 'boolean',
    ];

    public function match()
    {
        return $this->belongsTo(EventMatch::class, 'match_id');
    }

    /** A temporary match chat is one still linked to its match; transfer clears the link. */
    public function isTemporaryMatch(): bool
    {
        return $this->match_id !== null;
    }

    public function scopePermanent($query)
    {
        return $query->whereNull('match_id');
    }

    public function scopeTemporaryMatch($query)
    {
        return $query->whereNotNull('match_id');
    }

    public function participants()
    {
        return $this->hasMany(ConversationParticipant::class);
    }

    public function messages()
    {
        return $this->hasMany(Message::class);
    }

    public function lastMessage()
    {
        return $this->hasOne(Message::class)->latestOfMany();
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function community()
    {
        return $this->hasOne(EventCommunity::class);
    }

    /** An event group thread is the community for that event, not a match chat. */
    public function isCommunity(): bool
    {
        return $this->is_group
            && $this->event_id !== null
            && $this->match_id === null
            && $this->community()->exists();
    }
}
