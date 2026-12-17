<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserFollow;
use Illuminate\Support\Facades\DB;

/**
 * The single gate for "may this person see that person's attendance?".
 *
 * A ticket is private by default: buying one does not publish a person's plans.
 * Every surface (friends attending, profile event lists, counts) asks here so
 * the rule cannot drift between endpoints.
 */
class AttendanceVisibilityService
{
    public const EVERYONE = 'everyone';
    public const FOLLOWING = 'following';
    public const MUTUAL = 'mutual';
    public const ONLY_ME = 'only_me';

    public const OPTIONS = [self::EVERYONE, self::FOLLOWING, self::MUTUAL, self::ONLY_ME];

    public static function canView(?User $viewer, User $subject): bool
    {
        if ($viewer === null) {
            return false;
        }

        if ((int) $viewer->id === (int) $subject->id) {
            return true;
        }

        if (static::blocked($viewer->id, $subject->id)) {
            return false;
        }

        $visibility = $subject->attendance_visibility ?: self::EVERYONE;

        return match ($visibility) {
            self::EVERYONE => true,
            // "People I follow" — the audience is the accounts the subject follows.
            self::FOLLOWING => static::follows($subject->id, $viewer->id),
            self::MUTUAL => static::follows($subject->id, $viewer->id) && static::follows($viewer->id, $subject->id),
            default => false,
        };
    }

    /**
     * Batch form for list endpoints: filters the given subjects in a handful of
     * queries instead of two per row.
     *
     * @param  iterable<int>  $subjectIds
     * @return array<int, true>
     */
    public static function visibleSubjectIds(User $viewer, iterable $subjectIds): array
    {
        $ids = collect($subjectIds)->map(fn ($id) => (int) $id)->unique()->filter()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $subjects = User::whereIn('id', $ids)->get(['id', 'attendance_visibility']);

        $blocked = static::blockedIds($viewer->id, $ids->all());

        $followsThem = UserFollow::where('follower_id', $viewer->id)
            ->whereIn('following_id', $ids)
            ->pluck('following_id')
            ->flip();

        $theyFollow = UserFollow::where('following_id', $viewer->id)
            ->whereIn('follower_id', $ids)
            ->pluck('follower_id')
            ->flip();

        $visible = [];

        foreach ($subjects as $subject) {
            $id = (int) $subject->id;

            if ($id === (int) $viewer->id) {
                $visible[$id] = true;
                continue;
            }

            if (in_array($id, $blocked, true)) {
                continue;
            }

            $allowed = match ($subject->attendance_visibility ?: self::EVERYONE) {
                self::EVERYONE => true,
                self::FOLLOWING => $theyFollow->has($id),
                self::MUTUAL => $theyFollow->has($id) && $followsThem->has($id),
                default => false,
            };

            // Only visible ids are returned: callers use array_keys(), so a
            // false entry would otherwise read as "visible".
            if ($allowed) {
                $visible[$id] = true;
            }
        }

        return $visible;
    }

    /** Upcoming plans on a profile are a separate opt-in on top of attendance visibility. */
    public static function canViewUpcoming(?User $viewer, User $subject): bool
    {
        if ($viewer === null) {
            return false;
        }

        if ((int) $viewer->id === (int) $subject->id) {
            return true;
        }

        if (! $subject->show_upcoming_events || ! static::canView($viewer, $subject)) {
            return false;
        }

        // Where someone will be is more sensitive than where they have been: even
        // with the opt-in on, only mutual followers get the future list.
        return static::follows($viewer->id, $subject->id) && static::follows($subject->id, $viewer->id);
    }

    public static function blocked(int $a, int $b): bool
    {
        return DB::table('user_blocks')
            ->where(fn ($q) => $q->where('blocker_id', $a)->where('blocked_id', $b))
            ->orWhere(fn ($q) => $q->where('blocker_id', $b)->where('blocked_id', $a))
            ->exists();
    }

    /** @return list<int> */
    private static function blockedIds(int $viewerId, array $subjectIds): array
    {
        $rows = DB::table('user_blocks')
            ->where(function ($q) use ($viewerId, $subjectIds) {
                $q->where('blocker_id', $viewerId)->whereIn('blocked_id', $subjectIds);
            })
            ->orWhere(function ($q) use ($viewerId, $subjectIds) {
                $q->where('blocked_id', $viewerId)->whereIn('blocker_id', $subjectIds);
            })
            ->get();

        $ids = [];

        foreach ($rows as $row) {
            $ids[] = (int) $row->blocker_id === $viewerId ? (int) $row->blocked_id : (int) $row->blocker_id;
        }

        return array_values(array_unique($ids));
    }

    private static function follows(int $followerId, int $followingId): bool
    {
        return UserFollow::where('follower_id', $followerId)
            ->where('following_id', $followingId)
            ->exists();
    }
}
