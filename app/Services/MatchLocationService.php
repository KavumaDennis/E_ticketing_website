<?php

namespace App\Services;

use App\Models\EventMatch;
use App\Models\MatchLocationShare;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Meetup location sharing.
 *
 * Consent is per participant and separate from matching: confirming a match never
 * activates sharing. Precise coordinates are released only when every participant
 * has an active, unexpired row, and they are never copied into a notification.
 */
class MatchLocationService
{
    public function __construct(private readonly MatchConversationService $matches)
    {
    }

    public function requireLiveMatch(EventMatch $match, User $user): void
    {
        $this->matches->requireParticipant($match, $user);

        if (! $match->isOpen()) {
            throw new AuthorizationException('This match has ended or expired, so location sharing is off.');
        }

        if (! $match->isConfirmed()) {
            throw new AuthorizationException('Confirm the match with everyone before sharing locations.');
        }
    }

    /** Ask to share, or resume after a pause. Never starts sharing for anyone else. */
    public function request(EventMatch $match, User $user): MatchLocationShare
    {
        $this->requireLiveMatch($match, $user);

        $share = MatchLocationShare::firstOrNew([
            'event_match_id' => $match->id,
            'user_id' => $user->id,
        ]);

        $share->status = MatchLocationShare::STATUS_REQUESTED;
        $share->consented_at = now();
        $share->expires_at = $match->expires_at;
        $share->save();

        foreach ($this->otherParticipants($match, $user) as $other) {
            Notification::record(
                'match_meetup',
                $other,
                'Meetup request',
                ($user->full_name ?: 'Your match').' wants to share locations to find each other. Nothing is shared until you agree.',
                $match,
                $user,
                ['match_id' => (int) $match->id, 'event_id' => (int) $match->event_id]
            );
        }

        return $share;
    }

    /** Agree to share. Coordinates stay hidden until everyone has agreed. */
    public function accept(EventMatch $match, User $user): MatchLocationShare
    {
        $this->requireLiveMatch($match, $user);

        $share = MatchLocationShare::firstOrNew([
            'event_match_id' => $match->id,
            'user_id' => $user->id,
        ]);

        $share->status = MatchLocationShare::STATUS_ACTIVE;
        $share->consented_at = $share->consented_at ?? now();
        $share->expires_at = $match->expires_at;
        $share->save();

        return $share;
    }

    public function pause(EventMatch $match, User $user): MatchLocationShare
    {
        $this->matches->requireParticipant($match, $user);

        $share = MatchLocationShare::where('event_match_id', $match->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $share) {
            throw new AuthorizationException('You have not started location sharing for this match.');
        }

        $share->status = MatchLocationShare::STATUS_PAUSED;
        $share->latitude = null;
        $share->longitude = null;
        $share->accuracy_metres = null;
        $share->heading_degrees = null;
        $share->shared_at = null;
        $share->save();

        return $share;
    }

    public function stop(EventMatch $match, User $user): MatchLocationShare
    {
        $this->matches->requireParticipant($match, $user);

        $share = MatchLocationShare::firstOrNew([
            'event_match_id' => $match->id,
            'user_id' => $user->id,
        ]);

        $share->status = MatchLocationShare::STATUS_STOPPED;
        $share->consented_at = null;
        $share->latitude = null;
        $share->longitude = null;
        $share->accuracy_metres = null;
        $share->heading_degrees = null;
        $share->shared_at = null;
        $share->save();

        return $share;
    }

    /** A real device fix. Refuses to store anything unless this user is actively sharing. */
    public function update(EventMatch $match, User $user, array $position): MatchLocationShare
    {
        $this->requireLiveMatch($match, $user);

        $share = MatchLocationShare::where('event_match_id', $match->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $share || ! $share->isActive()) {
            throw new AuthorizationException('Turn on location sharing for this match before sending a position.');
        }

        $share->latitude = $position['latitude'];
        $share->longitude = $position['longitude'];
        $share->accuracy_metres = $position['accuracy'] ?? null;
        $share->heading_degrees = $position['heading'] ?? null;
        $share->shared_at = now();
        $share->save();

        return $share;
    }

    /**
     * The tracker payload. Positions are included only when every participant is
     * actively sharing; otherwise the client gets statuses and the venue, no fixes.
     */
    public function tracker(EventMatch $match, User $viewer): array
    {
        $this->matches->requireParticipant($match, $viewer);

        $shares = MatchLocationShare::where('event_match_id', $match->id)
            ->with('user')
            ->get()
            ->keyBy('user_id');

        $participantIds = $match->participantIds();
        $everyoneActive = count($participantIds) > 0;

        foreach ($participantIds as $id) {
            $share = $shares->get($id);

            if (! $share || ! $share->isActive()) {
                $everyoneActive = false;
                break;
            }
        }

        $event = $match->event;
        $mine = $shares->get($viewer->id);

        $participants = [];

        foreach (User::whereIn('id', $participantIds)->get() as $participant) {
            $share = $shares->get($participant->id);
            $isSelf = (int) $participant->id === (int) $viewer->id;
            $reveal = $everyoneActive || $isSelf;

            $entry = [
                'user' => \App\Http\Resources\UserResource::public($participant),
                'is_self' => $isSelf,
                'status' => $share?->status ?? 'not_started',
                'consented_at' => optional($share?->consented_at)->toIso8601String(),
                'shared_at' => $reveal ? optional($share?->shared_at)->toIso8601String() : null,
                'latitude' => $reveal && $share?->hasPosition() ? (float) $share->latitude : null,
                'longitude' => $reveal && $share?->hasPosition() ? (float) $share->longitude : null,
                'accuracy_metres' => $reveal ? $share?->accuracy_metres : null,
                'heading_degrees' => $reveal ? $share?->heading_degrees : null,
            ];

            // The beam is computed from real permitted fixes, never from a guess.
            if (! $isSelf && $reveal && $mine?->hasPosition() && $share?->hasPosition()) {
                $entry['distance_metres'] = round(MatchLocationShare::distanceMetres(
                    (float) $mine->latitude, (float) $mine->longitude,
                    (float) $share->latitude, (float) $share->longitude
                ));
                $entry['bearing_degrees'] = round(MatchLocationShare::bearingDegrees(
                    (float) $mine->latitude, (float) $mine->longitude,
                    (float) $share->latitude, (float) $share->longitude
                ), 1);
            } else {
                $entry['distance_metres'] = null;
                $entry['bearing_degrees'] = null;
            }

            $participants[] = $entry;
        }

        return [
            'match_id' => (int) $match->id,
            'kind' => $match->kind,
            'sharing_active' => $everyoneActive,
            'my_status' => $mine?->status ?? 'not_started',
            'expires_at' => optional($match->expires_at)->toIso8601String(),
            'participants' => $participants,
            'venue' => $event ? [
                'event_id' => (int) $event->id,
                'event_name' => $event->event_name,
                'location' => $event->location,
                'venue' => $event->venue,
            ] : null,
            'meeting_point' => $match->meeting_point_name ? [
                'name' => $match->meeting_point_name,
                'latitude' => $match->meeting_point_latitude,
                'longitude' => $match->meeting_point_longitude,
            ] : null,
        ];
    }

    private function otherParticipants(EventMatch $match, User $user): array
    {
        return User::whereIn('id', $match->participantIds())
            ->whereKeyNot($user->id)
            ->get()
            ->all();
    }
}