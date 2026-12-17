<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PulseReport extends Model
{
    public const TYPE_MOMENT = 'moment';
    public const TYPE_STREAM = 'stream';
    public const TYPE_MOMENT_COMMENT = 'moment_comment';
    public const TYPE_STREAM_COMMENT = 'stream_comment';

    public const REASONS = [
        'harassment',
        'nudity_or_sexual',
        'violence',
        'hate_speech',
        'spam',
        'minor_safety',
        'copyright',
        'other',
    ];

    protected $fillable = [
        'event_id',
        'reporter_id',
        'reportable_type',
        'reportable_id',
        'reason',
        'details',
        'status',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function reporter()
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
