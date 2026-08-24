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

        return [
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'username' => $user->username,
            'full_name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')),
            'email' => $includeEmail ? $user->email : null,
            'bio' => $user->bio ?? '',
            'avatar' => $user->getProfilePhotoUrlAttribute(),
            'is_verified' => (bool) $user->email_verified_at,
            'is_admin' => (bool) $user->is_admin,
            'last_seen_at' => optional($user->last_seen_at)->toIso8601String(),
            'followers_count' => (int) $user->getFollowersCountAttribute(),
            'following_count' => (int) $user->getFollowingCountAttribute(),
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

        unset($one['email']);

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