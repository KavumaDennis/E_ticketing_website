<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class Memory extends Model
{
    private static ?bool $viewsTableExists = null;
    private static ?bool $pinnedColumnExists = null;
    private static ?bool $collaboratorsTableExists = null;
    private static ?bool $likesTableExists = null;
    private static ?bool $commentsTableExists = null;

    public static function hasViewsTable(): bool
    {
        if (self::$viewsTableExists === null) {
            try {
                self::$viewsTableExists = Schema::hasTable('memory_views');
            } catch (\Throwable) {
                self::$viewsTableExists = false;
            }
        }
        return self::$viewsTableExists;
    }

    public static function hasPinnedColumn(): bool
    {
        if (self::$pinnedColumnExists === null) {
            try {
                self::$pinnedColumnExists = Schema::hasTable('memories') && Schema::hasColumn('memories', 'is_pinned');
            } catch (\Throwable) {
                self::$pinnedColumnExists = false;
            }
        }
        return self::$pinnedColumnExists;
    }

    public static function hasCollaboratorsTable(): bool
    {
        if (self::$collaboratorsTableExists === null) {
            try {
                self::$collaboratorsTableExists = Schema::hasTable('memory_collaborators');
            } catch (\Throwable) {
                self::$collaboratorsTableExists = false;
            }
        }
        return self::$collaboratorsTableExists;
    }

    public static function hasLikesTable(): bool
    {
        if (self::$likesTableExists === null) {
            try {
                self::$likesTableExists = Schema::hasTable('memory_likes');
            } catch (\Throwable) {
                self::$likesTableExists = false;
            }
        }
        return self::$likesTableExists;
    }

    public static function hasCommentsTable(): bool
    {
        if (self::$commentsTableExists === null) {
            try {
                self::$commentsTableExists = Schema::hasTable('memory_comments');
            } catch (\Throwable) {
                self::$commentsTableExists = false;
            }
        }
        return self::$commentsTableExists;
    }

    public const INTENT_EVENT_RECAP = 'event_recap';
    public const INTENT_POSTCARD = 'postcard';
    public const INTENT_FREEFORM = 'freeform';

    public const INTENTS = [
        self::INTENT_EVENT_RECAP,
        self::INTENT_POSTCARD,
        self::INTENT_FREEFORM,
    ];

    public const PRIVACY = ['public', 'followers', 'private'];

    public const MAX_MEDIA = 6;
    public const MAX_PINNED = 6;
    public const MAX_COLLABORATORS = 12;

    public const MAX_TITLE_LENGTH = 120;
    public const MAX_NOTE_LENGTH = 2000;

    protected $fillable = [
        'user_id',
        'event_id',
        'intent',
        'title',
        'note',
        'privacy',
        'is_pinned',
        'memory_date',
    ];

    protected $casts = [
        'memory_date' => 'date:Y-m-d',
        'is_pinned' => 'boolean',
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
        return $this->hasMany(MemoryMedia::class)->orderBy('order');
    }

    public function postcards()
    {
        return $this->belongsToMany(Postcard::class, 'memory_postcards')->withTimestamps();
    }

    public function collaborators()
    {
        return $this->belongsToMany(User::class, 'memory_collaborators')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function views()
    {
        return $this->hasMany(MemoryView::class);
    }

    public function likes()
    {
        return $this->hasMany(MemoryLike::class);
    }

    public function comments()
    {
        return $this->hasMany(MemoryComment::class);
    }

    public function rootComments()
    {
        return $this->hasMany(MemoryComment::class)->whereNull('parent_id');
    }

    /**
     * Same privacy rules as Postcards: public, followers, private (plus tagged Squad collaborators).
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
                if (self::hasCollaboratorsTable()) {
                    $q->orWhereHas('collaborators', fn ($c) => $c->where('users.id', $viewer->id));
                }
            }
        });
    }

    public function getFirstMediaUrlAttribute(): string
    {
        $media = $this->relationLoaded('media') ? $this->media->first() : $this->media()->first();

        return $media ? asset('storage/'.ltrim($media->path, '/')) : '';
    }

    public function getMediaUrlAttribute(): ?string
    {
        return $this->first_media_url ?: null;
    }
}
