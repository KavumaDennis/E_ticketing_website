<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Post extends Model
{
    use HasFactory, SoftDeletes;

    public const LIFETIME_MINUTES = 45;

    protected $fillable = [
        'user_id',
        'event_id',
        'caption',
        'privacy',
        'is_recap',
        'published_at',
        'expires_at',
    ];

    protected $casts = [
        'is_recap' => 'boolean',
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

    public function media()
    {
        return $this->hasMany(PostMedia::class)->orderBy('order');
    }

    public function likes()
    {
        return $this->hasMany(PostLike::class);
    }

    public function comments()
    {
        return $this->hasMany(PostComment::class)->latest();
    }

    public function rootComments()
    {
        return $this->hasMany(PostComment::class)->whereNull('parent_id')->latest();
    }

    public function hashtags()
    {
        return $this->belongsToMany(Hashtag::class, 'post_hashtag');
    }

    public function reposts()
    {
        return $this->hasMany(Repost::class);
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

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Only live, non-deleted posts. Expiry is enforced in the query so an
     * expired post is invisible even if no cleanup job has run.
     */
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
}
