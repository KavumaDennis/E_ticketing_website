<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeedSignal extends Model
{
    public $timestamps = false;

    public const ENTITY_TREND = 'trend';
    public const ENTITY_EVENT = 'event';
    public const ENTITY_POSTCARD = 'postcard';

    public const SIGNAL_IMPRESSION = 'impression';
    public const SIGNAL_DWELL = 'dwell';
    public const SIGNAL_WATCH_COMPLETE = 'watch_complete';
    public const SIGNAL_SKIP = 'skip';
    public const SIGNAL_NOT_INTERESTED = 'not_interested';
    public const SIGNAL_CLICK = 'click';

    protected $fillable = [
        'user_id',
        'entity_type',
        'entity_id',
        'signal',
        'duration_ms',
        'watch_ratio',
        'created_at',
    ];

    protected $casts = [
        'duration_ms' => 'integer',
        'watch_ratio' => 'float',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
