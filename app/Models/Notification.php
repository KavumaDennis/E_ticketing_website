<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Notification extends Model
{
    use HasFactory;

    /**
     * Activity types the app deep-links on. Adding one here means adding a destination in
     * src/notifications/deepLink.ts, so keep the two lists in step.
     */
    public const KINDS = [
        // Social: followers, likes, comments, replies, reposts & shares
        'follow',
        'organizer_follow',
        'postcard_like',
        'postcard_comment',
        'postcard_reply',
        'postcard_repost',
        'trend_like',
        'trend_comment',
        'trend_comment_like',
        'trend_share',
        'event_like',
        'event_comment',
        'event_comment_like',
        'event_save',
        'event_share',
        'experience_reaction',
        // Plans & recommendations
        'plan_invitation',
        'plan_response',
        'event_recommendation',
        // Messaging & calls
        'direct_message',
        'message_reaction',
        'incoming_call',
        'missed_call',
        'community_message',
        'community_announcement',
        // Event matching
        'match_request',
        'match_decision',
        'match_like',
        'match_created',
        'match_confirmation_request',
        'match_confirmed',
        'match_group_invitation',
        'match_meetup',
        'match_message',
        // PULSE live & moments
        'pulse_moment_reaction',
        'pulse_moment_comment',
        'pulse_moment_share',
        'pulse_stream_live',
        'pulse_stream_comment',
        'pulse_stream_reaction',
        // Engagement, wishlist, polls, flash drops
        'vibe_poll_vote',
        'wishlist_pool_contribution',
        'wishlist_pool_funded',
        'wishlist_pool_credited',
        'wishlist_secret_revealed',
        'wishlist_gift_thanked',
        'wishlist_flash_offer',
        'flash_drop_claimed',
        'crowd_prompt_reaction',
        // Tickets, rewards & marketing
        'ticket_transfer',
        'ticket_purchase',
        'ticket_sale',
        'ticket_gift_received',
        'wishlist_gift_reward',
        'promoter_sale',
        'promoter_payout',
        'organizer_fan_reward',
        'challenge_winner',
        'squad_unlocked',
        'squad_progress',
        'squad_nudge',
        'squad_checkin',
        'system',
    ];

    public const CATEGORY_KINDS = [
        'likes' => [
            'postcard_like',
            'trend_like',
            'trend_comment_like',
            'event_like',
            'event_comment_like',
            'event_save',
            'event_share',
            'trend_share',
            'postcard_repost',
            'experience_reaction',
            'message_reaction',
            'pulse_moment_reaction',
            'pulse_stream_reaction',
            'crowd_prompt_reaction',
            'match_like',
        ],
        'comments' => [
            'postcard_comment',
            'postcard_reply',
            'trend_comment',
            'event_comment',
            'pulse_moment_comment',
            'pulse_stream_comment',
        ],
        'followers' => [
            'follow',
            'organizer_follow',
        ],
        'messages' => [
            'direct_message',
            'message_reaction',
            'incoming_call',
            'missed_call',
            'match_message',
            'community_message',
            'community_announcement',
            'event_recommendation',
        ],
        'events' => [
            'event_like',
            'event_comment',
            'event_save',
            'event_share',
            'plan_invitation',
            'plan_response',
            'ticket_transfer',
            'ticket_purchase',
            'ticket_sale',
            'ticket_gift_received',
            'pulse_stream_live',
            'pulse_moment_reaction',
            'pulse_moment_comment',
            'vibe_poll_vote',
            'wishlist_pool_contribution',
            'wishlist_pool_funded',
            'wishlist_pool_credited',
            'wishlist_secret_revealed',
            'wishlist_gift_thanked',
            'wishlist_flash_offer',
            'flash_drop_claimed',
            'wishlist_gift_reward',
            'promoter_sale',
            'promoter_payout',
            'organizer_fan_reward',
            'challenge_winner',
            'squad_unlocked',
            'squad_progress',
            'squad_nudge',
            'squad_checkin',
        ],
        'matches' => [
            'match_request',
            'match_decision',
            'match_like',
            'match_created',
            'match_confirmation_request',
            'match_confirmed',
            'match_group_invitation',
            'match_meetup',
            'match_message',
        ],
    ];

    public function scopeForCategory($query, ?string $category)
    {
        if (! $category || ! isset(self::CATEGORY_KINDS[$category])) {
            return $query;
        }

        return $query->whereIn('kind', self::CATEGORY_KINDS[$category]);
    }

    protected $fillable = [
        'user_id',
        'actor_id',
        'title',
        'message',
        'type',
        'kind',
        'data',
        'read_at',
        'related_id',
        'related_type',
        'action_url',
    ];

    protected $casts = [
        'read_at' => 'datetime',
        'data' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** The user whose action produced this notification, when there was one. */
    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * Get the parent related model (Event, Trend, User, etc).
     */
    public function related()
    {
        return $this->morphTo();
    }

    /**
     * The one write path for social activity: who did it, to what, and how to open it.
     *
     * `$subject` is the record the recipient should land on (a plan, an event, a trend) and
     * `$data` is the small render payload the row shows before it is opened.
     */
    public static function record(
        string $kind,
        User $recipient,
        string $title,
        string $message,
        ?Model $subject = null,
        ?User $actor = null,
        array $data = [],
        string $type = 'info'
    ): self {
        return static::create([
            'user_id' => $recipient->id,
            'actor_id' => $actor?->id,
            'title' => $title,
            'message' => $message,
            'type' => $type,
            'kind' => $kind,
            'data' => $data ?: null,
            'related_id' => $subject?->getKey(),
            'related_type' => $subject ? get_class($subject) : null,
        ]);
    }
}
