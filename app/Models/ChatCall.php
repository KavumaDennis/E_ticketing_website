<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatCall extends Model
{
    public const TYPE_VOICE = 'voice';
    public const TYPE_VIDEO = 'video';

    public const STATUS_RINGING = 'ringing';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_ENDED = 'ended';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_MISSED = 'missed';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'uuid',
        'conversation_id',
        'caller_id',
        'callee_id',
        'call_type',
        'status',
        'room_name',
        'started_at',
        'answered_at',
        'ended_at',
        'duration_seconds',
        'ended_by',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'answered_at' => 'datetime',
        'ended_at' => 'datetime',
        'duration_seconds' => 'integer',
    ];

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function caller()
    {
        return $this->belongsTo(User::class, 'caller_id');
    }

    public function callee()
    {
        return $this->belongsTo(User::class, 'callee_id');
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [
            self::STATUS_ENDED,
            self::STATUS_DECLINED,
            self::STATUS_MISSED,
            self::STATUS_CANCELLED,
        ], true);
    }
}
