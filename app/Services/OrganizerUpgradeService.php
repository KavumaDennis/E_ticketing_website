<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Notification;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Handles transitioning a normal user into a full Organizer — either manually
 * via "Become an Organizer" or automatically once they create > 10 events.
 */
class OrganizerUpgradeService
{
    /** Strictly greater than 10 events (i.e. on the 11th event created). */
    public const AUTO_UPGRADE_THRESHOLD = 10;

    public function hostedEventsCount(User $user): int
    {
        $organizerIds = Organizer::where('user_id', $user->id)->pluck('id');

        $query = Event::query();
        $hasCreatorCol = Schema::hasColumn('events', 'created_by_user_id');

        if ($hasCreatorCol && $organizerIds->isNotEmpty()) {
            $query->where(function ($q) use ($user, $organizerIds) {
                $q->where('created_by_user_id', $user->id)
                    ->orWhereIn('organizer_id', $organizerIds);
            });
        } elseif ($hasCreatorCol) {
            $query->where('created_by_user_id', $user->id);
        } elseif ($organizerIds->isNotEmpty()) {
            $query->whereIn('organizer_id', $organizerIds);
        } else {
            return 0;
        }

        return (int) $query->count();
    }

    /**
     * Snapshot returned to the mobile app so Profile / CreateEvent / OrganizerStudio
     * can display progress toward auto-upgrade and account status.
     */
    public function statusFor(User $user): array
    {
        $organizer = Organizer::forManagingUser($user);
        $hostedCount = $this->hostedEventsCount($user);
        $isOrganizer = $organizer !== null || ($user->account_type === 'organizer');
        $remaining = $isOrganizer ? 0 : max(0, (self::AUTO_UPGRADE_THRESHOLD + 1) - $hostedCount);

        return [
            'is_organizer' => $isOrganizer,
            'account_type' => $isOrganizer ? 'organizer' : 'user',
            'hosted_events_count' => $hostedCount,
            'auto_upgrade_threshold' => self::AUTO_UPGRADE_THRESHOLD,
            'events_until_auto_upgrade' => $remaining,
            'upgraded_via' => $organizer?->upgraded_via,
            'auto_upgraded_at' => optional($organizer?->auto_upgraded_at)->toIso8601String(),
        ];
    }

    /**
     * Upgrade a user to an Organizer (or update their existing Organizer record),
     * migrate all their previously created personal events to that Organizer,
     * and record the owner team membership.
     *
     * @return array{organizer: Organizer, created: bool, migrated_events: int}
     */
    public function upgradeUser(User $user, array $attributes = [], string $via = 'manual'): array
    {
        return DB::transaction(function () use ($user, $attributes, $via) {
            $existing = Organizer::where('user_id', $user->id)->first();
            $created = false;

            if ($existing) {
                if (! empty($attributes)) {
                    $existing->update($attributes);
                }
                $organizer = $existing->fresh();
            } else {
                $defaultName = trim($user->full_name ?: ($user->first_name.' Events')) ?: ('Host #'.$user->id);
                $email = $attributes['business_email'] ?? $this->uniqueOrganizerEmail($user);

                $payload = array_merge([
                    'user_id' => $user->id,
                    'business_name' => $defaultName,
                    'business_email' => $email,
                    'contact_number' => $user->phone,
                    'description' => $user->bio ?: 'Events hosted by '.$defaultName,
                    'tier' => Organizer::TIER_FREE,
                    'payout_frequency' => 'weekly',
                    'is_verified' => false,
                ], $attributes);

                if (Schema::hasColumn('organizers', 'upgraded_via')) {
                    $payload['upgraded_via'] = $via;
                    $payload['auto_upgraded_at'] = $via === 'auto_threshold' ? now() : null;
                }

                $organizer = Organizer::create($payload);
                $created = true;
            }

            $organizer->members()->firstOrCreate(
                ['user_id' => $user->id],
                ['role' => 'owner']
            );

            if (Schema::hasColumn('users', 'account_type') && $user->account_type !== 'organizer') {
                $user->forceFill(['account_type' => 'organizer'])->saveQuietly();
            }

            $migrated = 0;
            if (Schema::hasColumn('events', 'created_by_user_id')) {
                $migrated = Event::where('created_by_user_id', $user->id)
                    ->whereNull('organizer_id')
                    ->update(['organizer_id' => $organizer->id]);
            }

            if ($created && $via === 'auto_threshold') {
                Notification::record(
                    'system',
                    $user,
                    'Welcome to Organizer Mode!',
                    'You have created more than '.self::AUTO_UPGRADE_THRESHOLD.' events and have been automatically upgraded to an Organizer. Complete your brand & payout details in Organizer Studio.',
                    $user,
                    $organizer,
                    [
                        'organizer_id' => (int) $organizer->id,
                        'upgraded_via' => 'auto_threshold',
                    ]
                );
            }

            return [
                'organizer' => $organizer->fresh(),
                'created' => $created,
                'migrated_events' => (int) $migrated,
            ];
        });
    }

    /**
     * Evaluate whether a user has crossed > 10 created events and should be
     * automatically promoted to an Organizer.
     */
    public function evaluateAutoUpgrade(User $user): ?Organizer
    {
        if (Organizer::where('user_id', $user->id)->exists()) {
            return null;
        }

        if ($this->hostedEventsCount($user) > self::AUTO_UPGRADE_THRESHOLD) {
            $result = $this->upgradeUser($user, [], 'auto_threshold');

            return $result['organizer'];
        }

        return null;
    }

    private function uniqueOrganizerEmail(User $user): string
    {
        $base = trim((string) $user->email);
        if ($base !== '' && ! Organizer::where('business_email', $base)->exists()) {
            return $base;
        }

        return 'organizer.'.$user->id.'@akavaako.local';
    }
}
