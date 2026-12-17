<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Message extends Model
{
    use SoftDeletes;

    protected $fillable = ['conversation_id', 'sender_id', 'body', 'type', 'event_id', 'pulse_stream_id', 'pulse_moment_id', 'reply_to_id'];

    public function pulseStream()
    {
        return $this->belongsTo(PulseStream::class, 'pulse_stream_id');
    }

    public function pulseMoment()
    {
        return $this->belongsTo(PulseMoment::class, 'pulse_moment_id');
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function attachments()
    {
        return $this->hasMany(MessageAttachment::class);
    }

    public function reads()
    {
        return $this->hasMany(MessageRead::class);
    }

    public function deliveries()
    {
        return $this->hasMany(MessageDelivery::class);
    }

    public function reactions()
    {
        return $this->hasMany(MessageReaction::class);
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function replyTo()
    {
        return $this->belongsTo(Message::class, 'reply_to_id');
    }
}
