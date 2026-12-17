<?php

namespace App\Services;

use App\Models\Event;
use App\Models\MatchAvailability;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Models\User;
use App\Support\EventStaff;
use Illuminate\Support\Facades\DB;

/**
 * Attendance verification for Event Matching.
 *
 * A paid purchase is not attendance: only a scan by authorised event staff creates a
 * check-in, and only a check-in makes someone eligible to match at that event. The
 * holder is read from the ticket's current purchase, which is what a completed
 * transfer rewrites, so a transferred ticket verifies the person who now owns it.
 */
class AttendanceService
{
    /**
     * TODO(revert): Temporary UI simulation unlock so Event Matching & PULSE can be
     * previewed and styled without a scanned door ticket. Set back to false later.
     */
    public const TEMP_UI_UNLOCK = true;

    /** Result codes the scanner UI switches on. */
    public const OK = 'checked_in';
    public const DUPLICATE = 'already_checked_in';
    public const NOT_FOUND = 'not_found';
    public const UNPAID = 'unpaid';
    public const NO_HOLDER = 'no_holder';
    public const TRANSFERRING = 'transferring';
    public const CLOSED = 'window_closed';
    public const FORBIDDEN = 'forbidden';

    public function checkIn(Event $event, string $rawCode, User $scanner, ?string $note = null): array
    {
        $role = EventStaff::canScan($event, $scanner);

        if ($role === null) {
            return ['result' => self::FORBIDDEN, 'message' => 'Only this event\'s organiser or entrance staff can check tickets in.'];
        }

        if (! $event->checkInWindowOpen()) {
            return ['result' => self::CLOSED, 'message' => 'Check-in is not open for this event yet, or the event has finished.'];
        }

        $code = strtoupper(trim($rawCode));

        if ($code === '') {
            return ['result' => self::NOT_FOUND, 'message' => 'Scan a ticket QR code to check someone in.'];
        }

        return DB::transaction(function () use ($event, $code, $scanner, $role, $note) {
            // Scoped to the event so a code from another event can never be replayed here.
            $ticket = Ticket::where('event_id', $event->id)
                ->where('ticket_code', $code)
                ->lockForUpdate()
                ->first();

            if (! $ticket) {
                return ['result' => self::NOT_FOUND, 'message' => 'No ticket for this event matches that code.'];
            }

            $existing = TicketCheckIn::where('ticket_id', $ticket->id)->first();

            if ($existing) {
                return [
                    'result' => self::DUPLICATE,
                    'message' => 'This ticket was already checked in.',
                    'check_in' => $existing->load('user'),
                ];
            }

            $purchase = $ticket->purchase;

            if (! $purchase || ! $purchase->isPaid()) {
                return ['result' => self::UNPAID, 'message' => 'This ticket is not paid for, so it cannot be checked in.'];
            }

            if ($purchase->user_id === null) {
                return ['result' => self::NO_HOLDER, 'message' => 'This ticket has no account attached to it.'];
            }

            if ($ticket->isPendingTransfer()) {
                return ['result' => self::TRANSFERRING, 'message' => 'This ticket is mid-transfer. The holder must accept or cancel it first.'];
            }

            $holder = User::find($purchase->user_id);

            if (! $holder) {
                return ['result' => self::NO_HOLDER, 'message' => 'This ticket has no account attached to it.'];
            }

            $checkIn = TicketCheckIn::create([
                'ticket_id' => $ticket->id,
                'event_id' => $event->id,
                'user_id' => $holder->id,
                'scanned_by_user_id' => $scanner->id,
                'scanned_by_role' => $role,
                'ticket_code' => $ticket->ticket_code,
                'note' => $note,
                'checked_in_at' => now(),
            ]);

            // tickets.status already carries a 'used' value that nothing wrote before.
            $ticket->status = 'used';
            $ticket->save();

            // Someone who opted in before arriving becomes eligible the moment they are scanned.
            $availability = MatchAvailability::where('event_id', $event->id)
                ->where('user_id', $holder->id)
                ->first();

            if ($availability) {
                $availability->attendance_verified_at = $checkIn->checked_in_at;
                $availability->save();
            }

            // Auto-mint verified "I Was Actually There" Event Passport Stamp!
            try {
                app(EngagementEcosystemService::class)->mintPassportStamp($checkIn);
            } catch (\Throwable) {
                // Non-blocking: never fail door check-in if stamp minting hits an edge case.
            }

            // Squad Arrival Radar + Full-Squad Attendance Bonus when squadmates check in.
            try {
                app(\App\Services\Marketing\SquadDropService::class)->handleMemberCheckedIn($checkIn);
            } catch (\Throwable) {
                // Non-blocking: never fail door check-in if squad radar hits an edge case.
            }

            return [
                'result' => self::OK,
                'message' => ($holder->full_name ?: 'Attendee').' is checked in.',
                'check_in' => $checkIn->load('user'),
            ];
        });
    }

    public function isVerified(User $user, Event $event): bool
    {
        if (self::TEMP_UI_UNLOCK) {
            return true;
        }

        return TicketCheckIn::where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->exists();
    }

    public function verifiedAt(User $user, Event $event): ?\Illuminate\Support\Carbon
    {
        $at = TicketCheckIn::where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->value('checked_in_at');

        if ($at === null && self::TEMP_UI_UNLOCK) {
            return now();
        }

        return $at === null ? null : \Illuminate\Support\Carbon::parse($at);
    }

    /** Event ids this user has physically checked in to, newest first. */
    public function verifiedEvents(User $user, bool $activeOnly = false)
    {
        $query = Event::whereIn('id', TicketCheckIn::where('user_id', $user->id)->select('event_id'))
            ->orderByDesc('event_date');

        $events = $query->get();

        if ($activeOnly) {
            $events = $events->filter(fn (Event $event) => $event->matchingIsActive())->values();
        }

        return $events;
    }
}