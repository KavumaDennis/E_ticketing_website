<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

use App\Models\TicketPurchase;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, HasApiTokens;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'phone',
        'password',
        'username',
        'bio',
        'profile_pic',
        'google_id',
        'facebook_id',
        'apple_id',
        'avatar',
        'dm_privacy_mode',
        'attendance_visibility',
        'show_upcoming_events',
        'show_on_leaderboards',
        'last_seen_at',
        'account_type',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'dm_privacy_mode' => 'boolean',
            'attendance_visibility' => 'string',
            'show_upcoming_events' => 'boolean',
            'show_on_leaderboards' => 'boolean',
            'last_seen_at' => 'datetime',
            'reputation_score' => 'integer',
            'reward_balance' => 'integer',
            'promoter_cash_balance' => 'float',
            'promoter_pending_balance' => 'float',
        ];
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function (User $user) {
            if (empty($user->referral_code)) {
                $user->referral_code = static::generateUniqueReferralCode($user->username ?: $user->first_name);
            }
        });
    }

    public static function generateUniqueReferralCode(?string $seed = null): string
    {
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $seed) ?: 'AKV');
        $prefix = substr($prefix, 0, 5);
        if (strlen($prefix) < 3) {
            $prefix = str_pad($prefix, 3, 'X');
        }

        do {
            $code = $prefix.strtoupper(\Illuminate\Support\Str::random(5));
        } while (static::where('referral_code', $code)->exists());

        return $code;
    }

    public function ensureReferralCode(): string
    {
        if (! empty($this->referral_code)) {
            return (string) $this->referral_code;
        }

        $code = static::generateUniqueReferralCode($this->username ?: $this->first_name);
        $this->forceFill(['referral_code' => $code])->saveQuietly();

        return $code;
    }

    public function creatorAttributions()
    {
        return $this->hasMany(CreatorAttribution::class, 'promoter_user_id');
    }

    public function promoterWalletLedger()
    {
        return $this->hasMany(PromoterWalletLedger::class);
    }

    public function promoterPayoutRequests()
    {
        return $this->hasMany(PromoterPayoutRequest::class);
    }

    public function promoterMilestoneClaims()
    {
        return $this->hasMany(PromoterMilestoneClaim::class);
    }

    public function squadDropsLed()
    {
        return $this->hasMany(EventSquadDrop::class, 'leader_user_id');
    }

    public function squadMemberships()
    {
        return $this->hasMany(EventSquadMember::class);
    }

    public function likes()
    {
        return $this->hasMany(Like::class);
    }

    public function savedEvents()
    {
        return $this->hasMany(SavedEvent::class);
    }

    public function activeSavedEvents()
    {
        return $this->savedEvents()->whereHas('event', fn ($q) => $q->upcoming());
    }

    public function followedOrganizers()
    {
        return $this->belongsToMany(Organizer::class, 'organizer_followers', 'user_id', 'organizer_id');
    }

    public function trends()
    {
        return $this->hasMany(Trend::class);
    }

    // Users who follow this user
    public function followers()
    {
        return $this->hasMany(UserFollow::class, 'following_id');
    }

    // Users this user is following
    public function following()
    {
        return $this->hasMany(UserFollow::class, 'follower_id');
    }

    // Check if current user is following another user
    public function isFollowing($userId)
    {
        return $this->following()->where('following_id', $userId)->exists();
    }

    /**
     * Akavaako has no friend table: a friendship is the pair of mutual user_follows rows.
     * Plan invitations are limited to friends, so this is the one place that decides it.
     */
    public function isFriendsWith($userId)
    {
        if ((int) $userId === (int) $this->id) {
            return false;
        }

        return $this->following()->where('following_id', $userId)->exists()
            && UserFollow::where('follower_id', $userId)->where('following_id', $this->id)->exists();
    }

    /** Ids of everyone this user is mutually following. */
    public function friendIds()
    {
        $followingIds = $this->following()->pluck('following_id');

        return UserFollow::query()
            ->where('following_id', $this->id)
            ->whereIn('follower_id', $followingIds)
            ->pluck('follower_id')
            ->all();
    }

    /** Both name parts are optional, so callers can ask for one display string. */
    public function getFullNameAttribute(): string
    {
        return trim(($this->first_name ?? '').' '.($this->last_name ?? ''));
    }

    /**
     * Contact discovery matches digits, not formatting: "+256 772 000 111", "0772 000 111"
     * and "256772000111" are the same person. Ugandan numbers become E.164 without the
     * plus; other countries keep their own digits if the length is plausible.
     */
    public static function normalisePhone(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw) ?? '';

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = '256'.substr($digits, 1);
        } elseif (strlen($digits) === 9 && str_starts_with($digits, '7')) {
            $digits = '256'.$digits;
        }

        return strlen($digits) >= 9 && strlen($digits) <= 15 ? $digits : null;
    }

    /** What the phone sends instead of an address book. */
    public static function hashPhone(string $normalised): string
    {
        return hash('sha256', $normalised);
    }

    /** phone_hash is derived here so it can never drift from the number it stands for. */
    public function setPhoneAttribute($value): void
    {
        $normalised = static::normalisePhone($value);

        $this->attributes['phone'] = $normalised;
        $this->attributes['phone_hash'] = $normalised === null ? null : static::hashPhone($normalised);
    }

    // Optional accessor for followers count
    public function getFollowersCountAttribute()
    {
        return $this->followers()->count();
    }

    // Optional accessor for following count
    public function getFollowingCountAttribute()
    {
        return $this->following()->count();
    }


    public function purchases()
    {
        return $this->hasMany(Purchase::class);
    }

    public function organizer()
    {
        return $this->hasOne(Organizer::class);
    }

    public function ticketPurchases()
    {
        return $this->hasMany(TicketPurchase::class);
    }

    public function wishlistItems()
    {
        return $this->hasMany(EventWishlistItem::class);
    }

    public function giftsSent()
    {
        return $this->hasMany(TicketGiftOrder::class, 'gifter_id');
    }

    public function giftsReceived()
    {
        return $this->hasMany(TicketGiftOrder::class, 'recipient_id');
    }

    /* ===================== REWARDS (Phase 4) ===================== */

    // Append-only reward token ledger (users.reward_balance is written only
    // by RewardService, never mass-assigned).
    public function rewardLedger()
    {
        return $this->hasMany(RewardLedger::class);
    }

    public function reputationEvents()
    {
        return $this->hasMany(ReputationEvent::class);
    }

    public function rewardRedemptions()
    {
        return $this->hasMany(RewardRedemption::class);
    }

    public function achievements()
    {
        return $this->hasMany(UserAchievement::class);
    }

    public function unlockedAchievements()
    {
        return $this->belongsToMany(
            AchievementDefinition::class,
            'user_achievements',
            'user_id',
            'achievement_id'
        )->withPivot(['unlocked_at', 'metadata'])->withTimestamps();
    }

    /** The rows that make this user a member of event communities. */
    public function communityParticipations()
    {
        return $this->hasMany(ConversationParticipant::class);
    }

    public function tickets()
    {
        return $this->hasManyThrough(
            Ticket::class,
            TicketPurchase::class
        );
    }

    public function ticketTransfers()
    {
        return $this->hasMany(TicketTransfer::class, 'sender_id');
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class);
    }

    public function unreadNotificationsCount()
    {
        return $this->notifications()->whereNull('read_at')->count();
    }

    public function blockedUsers()
    {
        return $this->belongsToMany(User::class, 'user_blocks', 'blocker_id', 'blocked_id')->withTimestamps();
    }

    public function blockedByUsers()
    {
        return $this->belongsToMany(User::class, 'user_blocks', 'blocked_id', 'blocker_id')->withTimestamps();
    }

    public function hasBlocked($userId): bool
    {
        return $this->blockedUsers()->where('blocked_id', $userId)->exists();
    }

    public function isBlockedBy($userId): bool
    {
        return $this->blockedByUsers()->where('blocker_id', $userId)->exists();
    }

    /**
     * Whether this user may open a direct thread with $recipient: never self, never across a
     * block, and when the recipient keeps DM privacy on only if this user follows them (or an
     * organizer page they own).
     */
    public function canDirectMessage(User $recipient): bool
    {
        if ((int) $this->id === (int) $recipient->id) {
            return false;
        }

        if ($this->hasBlocked($recipient->id) || $recipient->hasBlocked($this->id)) {
            return false;
        }

        if (! ($recipient->dm_privacy_mode ?? true)) {
            return true;
        }

        return $this->isFollowing($recipient->id)
            || $this->followedOrganizers()->where('organizers.user_id', $recipient->id)->exists();
    }


    public function organizerMemberships()
    {
        return $this->hasMany(OrganizerMember::class);
    }

    public function matchAvailabilities()
    {
        return $this->hasMany(MatchAvailability::class);
    }

    public function ticketCheckIns()
    {
        return $this->hasMany(TicketCheckIn::class);
    }

    public function matchPreference()
    {
        return $this->hasOne(MatchPreference::class);
    }

    public function matchingGroupMemberships()
    {
        return $this->hasMany(MatchingGroupMember::class);
    }

    public function experiences()
    {
        return $this->hasMany(Postcard::class)->where('kind', Postcard::KIND_EXPERIENCE);
    }

    public function activeExperiences()
    {
        return $this->experiences()->where('expires_at', '>', now());
    }

    public function getHasActiveExperienceAttribute()
    {
        return $this->activeExperiences()->exists();
    }
    public function posts()
    {
        return $this->hasMany(Post::class);
    }

    public function postcards()
    {
        return $this->hasMany(Postcard::class);
    }

    public function memories()
    {
        return $this->hasMany(Memory::class);
    }

    public function reminderPreference()
    {
        return $this->hasOne(ReminderPreference::class);
    }


    public function getProfilePhotoUrlAttribute()
    {
        if ($this->profile_pic) {
            return asset('storage/' . $this->profile_pic);
        }

        if ($this->avatar) {
            return $this->avatar;
        }

        return asset('default.png');
    }
}



