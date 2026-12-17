<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Postcard extends Model
{
    use HasFactory, SoftDeletes;

    public const KIND_POSTCARD = 'postcard';
    public const KIND_EXPERIENCE = 'experience';

    public const LIFETIME_MINUTES = 45;
    public const EXPERIENCE_LIFETIME_HOURS = 24;

    public const PRIVACY = ['public', 'followers', 'private'];

    protected $fillable = [
        'user_id',
        'event_id',
        'place_id',
        'kind',
        'caption',
        'privacy',
        'is_recap',
        'verified_attendance',
        'location',
        'published_at',
        'expires_at',
    ];

    protected $casts = [
        'is_recap' => 'boolean',
        'verified_attendance' => 'boolean',
        'published_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function place()
    {
        return $this->belongsTo(Place::class);
    }

    public function media()
    {
        return $this->hasMany(PostcardMedia::class)->orderBy('order');
    }

    public function likes()
    {
        return $this->hasMany(PostcardLike::class);
    }

    public function comments()
    {
        return $this->hasMany(PostcardComment::class)->latest();
    }

    public function rootComments()
    {
        return $this->hasMany(PostcardComment::class)->whereNull('parent_id')->latest();
    }

    public function hashtags()
    {
        return $this->belongsToMany(Hashtag::class, 'hashtag_postcard');
    }

    public function reposts()
    {
        return $this->hasMany(PostcardRepost::class);
    }

    public function views()
    {
        return $this->hasMany(PostcardView::class);
    }

    public function memories()
    {
        return $this->belongsToMany(Memory::class, 'memory_postcards')->withTimestamps();
    }

    public function isLikedBy($user): bool
    {
        $userId = $user instanceof User ? $user->id : $user;

        return $this->likes()->where('user_id', $userId)->exists();
    }

    public function isRepostedBy($user): bool
    {
        $userId = $user instanceof User ? $user->id : $user;

        return $this->reposts()
            ->where('user_id', $userId)
            ->where('expires_at', '>', now())
            ->exists();
    }

    public function isViewedBy($user): bool
    {
        if (! $user) {
            return false;
        }

        $userId = $user instanceof User ? $user->id : $user;

        return $this->views()->where('user_id', $userId)->exists();
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function scopeActive($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
        });
    }

    public function scopeRecaps($query)
    {
        return $query->where('is_recap', true);
    }

    public function scopeOfKind($query, string $kind)
    {
        return $query->where('kind', $kind);
    }

    /**
     * Visibility follows the platform privacy rules:
     *  - public: everyone
     *  - followers: the author and users who follow the author
     *  - private: the author only
     */
    public function scopeVisibleTo($query, ?User $viewer)
    {
        return $query->where(function ($q) use ($viewer) {
            $q->where('privacy', 'public');

            if ($viewer) {
                $q->orWhere('user_id', $viewer->id);
                $q->orWhere(function ($inner) use ($viewer) {
                    $inner->where('privacy', 'followers')
                        ->whereIn('user_id', $viewer->following()->select('following_id'));
                });
            }
        });
    }

    public function getFirstMediaUrlAttribute(): string
    {
        $media = $this->relationLoaded('media') ? $this->media->first() : $this->media()->first();

        return $media ? asset('storage/'.ltrim($media->path, '/')) : '';
    }

    public function getMediaPathAttribute(): ?string
    {
        $media = $this->relationLoaded('media') ? $this->media->first() : $this->media()->first();

        return $media?->path;
    }

    public function getMediaTypeAttribute(): ?string
    {
        $media = $this->relationLoaded('media') ? $this->media->first() : $this->media()->first();

        return $media?->type;
    }

    public function getMediaUrlAttribute(): ?string
    {
        $path = $this->media_path;

        return $path ? asset('storage/'.ltrim($path, '/')) : null;
    }

    public function getViewCountAttribute(): int
    {
        return (int) $this->views()->count();
    }
}
