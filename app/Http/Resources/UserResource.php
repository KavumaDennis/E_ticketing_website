<?php

namespace App\Http\Resources;

use App\Models\User;

/**
 * Transforms a User into a safe, public JSON representation for the mobile app.
 *
 * Sensitive fields (password, remember_token, payment details, tokens) are never
 * included because they are already hidden on the model, and we further restrict
 * which fields are exposed here.
 */
class UserResource
{
    public static function one(?User $user, bool $includeEmail = false): ?array
    {
        if (! $user) {
            return null;
        }

        $repScore = (int) ($user->reputation_score ?? 0);
        $repLevel = null;
        foreach ((array) config('rewards.levels', []) as $lvl) {
            if ($repScore >= (int) ($lvl['min_score'] ?? 0)) {
                $repLevel = $lvl['name'] ?? $repLevel;
            }
        }

        // Avoid N+1 queries on list responses: use eager-loaded counts/relations when available
        // and only auto-generate referral codes when serializing the user's own profile.
        $hasOrganizerRelation = $user->relationLoaded('organizer');
        $isOrganizer = $user->account_type === 'organizer'
            || ($hasOrganizerRelation ? $user->organizer !== null : ($includeEmail && \App\Models\Organizer::where('user_id', $user->id)->exists()));

        $followersCount = $user->getAttribute('followers_count') !== null
            ? (int) $user->getAttribute('followers_count')
            : (int) $user->getFollowersCountAttribute();

        $followingCount = $user->getAttribute('following_count') !== null
            ? (int) $user->getAttribute('following_count')
            : (int) $user->getFollowingCountAttribute();

        return [
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'username' => $user->username,
            'referral_code' => $includeEmail ? $user->ensureReferralCode() : ($user->referral_code ?? null),
            'full_name' => $user->full_name,
            'email' => $includeEmail ? $user->email : null,
            // Self-only, like email: a number is what contact discovery matches on, so
            // exposing it to other viewers would defeat the hash-based lookup.
            'phone' => $includeEmail ? $user->phone : null,
            'promoter_cash_balance' => $includeEmail ? (float) ($user->promoter_cash_balance ?? 0) : null,
            'promoter_pending_balance' => $includeEmail ? (float) ($user->promoter_pending_balance ?? 0) : null,
            'reputation_score' => $repScore,
            'reputation_level' => $repLevel,
            'bio' => $user->bio ?? '',
            'avatar' => $user->getProfilePhotoUrlAttribute(),
            'is_verified' => (bool) $user->email_verified_at,
            'is_admin' => (bool) $user->is_admin,
            'account_type' => $isOrganizer ? 'organizer' : ($user->account_type ?? 'user'),
            'is_organizer' => $isOrganizer,
            'hosted_events_count' => $includeEmail ? app(\App\Services\OrganizerUpgradeService::class)->hostedEventsCount($user) : null,
            'auto_upgrade_threshold' => $includeEmail ? \App\Services\OrganizerUpgradeService::AUTO_UPGRADE_THRESHOLD : null,
            'last_seen_at' => optional($user->last_seen_at)->toIso8601String(),
            'is_online' => (bool) ($user->last_seen_at
                && $user->last_seen_at->gt(now()->subSeconds(\App\Http\Middleware\TouchLastSeen::ONLINE_WINDOW_SECONDS))),
            'followers_count' => $followersCount,
            'following_count' => $followingCount,
            'created_at' => optional($user->created_at)->toIso8601String(),
        ];
    }

    /**
     * A minimal public representation (no email) used in follower lists.
     */
    public static function public(?User $user): ?array
    {
        $one = static::one($user, includeEmail: false);

        if (! $one) {
            return null;
        }

        // Contact discovery and follower lists describe someone else's account: neither the
        // email nor the number behind a match belongs in that payload.
        unset($one['email'], $one['phone'], $one['promoter_cash_balance'], $one['promoter_pending_balance']);

        return $one;
    }

    /**
     * @param  iterable<User>  $users
     */
    public static function many(iterable $users, bool $includeEmail = false): array
    {
        return array_values(array_map(fn ($user) => static::one($user, $includeEmail), iterator_to_array($users)));
    }
}
