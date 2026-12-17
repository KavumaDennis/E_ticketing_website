<?php

namespace App\Support;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\User;

/**
 * The one place that answers "may this person act as staff for this event?".
 *
 * Api/V1 controllers historically only compared against the organizer's owning user,
 * which left entrance attendants (organizer_members.role = support) unable to scan
 * tickets. Both questions now resolve through the existing membership roles.
 */
class EventStaff
{
    /** Roles allowed to edit the event itself. Mirrors EventPolicy. */
    public const MANAGER_ROLES = ['owner', 'editor'];

    /** Roles allowed to scan tickets at the door. Support is the entrance attendant. */
    public const SCANNER_ROLES = ['owner', 'editor', 'support'];

    public static function organizerFor(Event $event): ?Organizer
    {
        $organizerId = $event->getAttribute('organizer_id');

        if ($organizerId === null) {
            return null;
        }

        return $event->relationLoaded('organizer')
            ? $event->organizer
            : Organizer::find($organizerId);
    }

    public static function canManage(Event $event, User $user): bool
    {
        return static::roleFor($event, $user, static::MANAGER_ROLES) !== null;
    }

    /** The staff role this user holds for the event, or null when they hold none. */
    public static function canScan(Event $event, User $user): ?string
    {
        return static::roleFor($event, $user, static::SCANNER_ROLES);
    }

    private static function roleFor(Event $event, User $user, array $roles): ?string
    {
        $organizer = static::organizerFor($event);

        if ($organizer) {
            if ((int) $organizer->user_id === (int) $user->id) {
                return 'owner';
            }

            $role = $organizer->members()
                ->where('user_id', $user->id)
                ->whereIn('role', $roles)
                ->value('role');

            if ($role !== null) {
                return (string) $role;
            }
        }

        // Personal/normal-user hosted event before organizer upgrade
        $creatorId = $event->getAttribute('created_by_user_id');
        if ($creatorId !== null && (int) $creatorId === (int) $user->id) {
            return 'owner';
        }

        return null;
    }
}