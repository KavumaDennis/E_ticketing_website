<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class PulseMoment extends Model
{
    use SoftDeletes;

    public const TYPE_IMAGE = 'image';
    public const TYPE_VIDEO = 'video';

    public const MODERATION_APPROVED = 'approved';
    public const MODERATION_FLAGGED = 'flagged';
    public const MODERATION_REMOVED = 'removed';

    protected $fillable = [
        'uuid',
        'event_id',
        'user_id',
        'media_type',
        'media_path',
        'thumbnail_path',
        'mime_type',
        'file_size',
        'width',
        'height',
        'duration_seconds',
        'caption',
        'is_sensitive',
        'moderation_status',
        'moderated_by',
        'moderation_reason',
        'promoted_to_trend_id',
        'likes_count',
        'reactions_count',
        'comments_count',
        'shares_count',
        'views_count',
    ];

    protected $casts = [
        'file_size' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'duration_seconds' => 'integer',
        'is_sensitive' => 'boolean',
        'likes_count' => 'integer',
        'reactions_count' => 'integer',
        'comments_count' => 'integer',
        'shares_count' => 'integer',
        'views_count' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (PulseMoment $moment) {
            if (! $moment->uuid) {
                $moment->uuid = (string) Str::uuid();
            }
        });
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function reactions()
    {
        return $this->hasMany(PulseMomentReaction::class, 'moment_id');
    }

    public function comments()
    {
        return $this->hasMany(PulseMomentComment::class, 'moment_id');
    }

    public function promotedTrend()
    {
        return $this->belongsTo(Trend::class, 'promoted_to_trend_id');
    }

    public function scopeVisible($query)
    {
        return $query->where('moderation_status', '!=', self::MODERATION_REMOVED);
    }
}
