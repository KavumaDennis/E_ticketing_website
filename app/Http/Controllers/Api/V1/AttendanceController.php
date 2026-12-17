<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\EventResource;
use App\Models\Event;
use App\Models\MatchAvailability;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Services\AttendanceService;
use App\Support\EventStaff;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Door scanning and the attendance record Event Matching is gated on.
 */
class AttendanceController extends ApiController
{
    public function __construct(private readonly AttendanceService $attendance)
    {
    }

    /**
     * POST /api/v1/events/{event}/check-in  { code, note? }
     *
     * Staff only. The QR payload is the bare ticket code, so the code is a bearer
     * secret: it is never echoed back to a non-staff caller and every scan is
     * attributed to the staff member who performed it.
     */
    public function checkIn(Request $request, Event $event): JsonResponse
    {
        $validated = $request->validate([
            'code' => 'required|string|max:64',
            'note' => 'nullable|string|max:280',
        ]);

        $result = $this->attendance->checkIn(
            $event,
            $validated['code'],
            $request->user(),
            $validated['note'] ?? null
        );

        if ($result['result'] === AttendanceService::FORBIDDEN) {
            return response()->json([
                'success' => false,
                'message' => $result['message'],
                'errors' => [],
            ], 403);
        }

        if ($result['result'] !== AttendanceService::OK) {
            $payload = [
                'success' => false,
                'message' => $result['message'],
                'errors' => ['code' => [$result['message']]],
                'data' => ['result' => $result['result']],
            ];

            if (isset($result['check_in'])) {
                $payload['data']['previous_check_in'] = $this->shapeCheckIn($result['check_in']);
            }

            return response()->json($payload, 422);
        }

        return $this->ok($result['message'], [
            'result' => $result['result'],
            'check_in' => $this->shapeCheckIn($result['check_in']),
        ], 201);
    }

    /**
     * GET /api/v1/events/{event}/attendance
     *
     * The door list. Staff only — an attendee must not be able to enumerate who else
     * is in the room outside of the matching discovery they opted into.
     */
    public function index(Request $request, Event $event): JsonResponse
    {
        $this->abortUnless(
            EventStaff::canScan($event, $request->user()) !== null,
            'Only this event\'s organiser or entrance staff can view the attendance list.'
        );

        $rows = TicketCheckIn::where('event_id', $event->id)
            ->with(['user', 'scanner'])
            ->orderByDesc('checked_in_at')
            ->paginate((int) ($request->integer('per_page', 30) ?: 30));

        $sold = Ticket::where('event_id', $event->id)
            ->whereHas('purchase', fn ($q) => $q->where('status', 'paid'))
            ->count();

        return $this->paged($rows, 'Attendance retrieved.', [
            'check_ins' => collect($rows->items())->map(fn ($row) => $this->shapeCheckIn($row))->values(),
            'summary' => [
                'checked_in' => TicketCheckIn::where('event_id', $event->id)->count(),
                'paid_tickets' => $sold,
                'matching_opted_in' => MatchAvailability::where('event_id', $event->id)
                    ->where('status', MatchAvailability::STATUS_AVAILABLE)->count(),
                'check_in_open' => $event->checkInWindowOpen(),
            ],
        ]);
    }

    /**
     * GET /api/v1/me/attendance
     *
     * The events this user may match at, with the exact lifecycle state so the client
     * can tell "awaiting check-in" apart from "onboarding incomplete".
     */
    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();

        $checkIns = TicketCheckIn::where('user_id', $user->id)
            ->with('event.organizer')
            ->orderByDesc('checked_in_at')
            ->get();

        $availabilities = MatchAvailability::where('user_id', $user->id)
            ->whereIn('event_id', $checkIns->pluck('event_id'))
            ->get()
            ->keyBy('event_id');

        $events = $checkIns->map(function (TicketCheckIn $checkIn) use ($availabilities, $user) {
            $event = $checkIn->event;

            if (! $event) {
                return null;
            }

            $availability = $availabilities->get($event->id);

            return [
                'event' => EventResource::one($event, $user),
                'checked_in_at' => optional($checkIn->checked_in_at)->toIso8601String(),
                'attendance_verified' => true,
                'matching_active' => $event->matchingIsActive(),
                'matching_ends_at' => optional($event->matchingEndsAt())->toIso8601String(),
                'matching' => $this->matchingState($availability, $event),
            ];
        })->filter()->values();

        // Tickets bought but not yet scanned: the client shows these as "awaiting check-in".
        $awaiting = Ticket::whereHas('purchase', fn ($q) => $q->where('user_id', $user->id)->where('status', 'paid'))
            ->whereNotIn('event_id', $checkIns->pluck('event_id'))
            ->whereDoesntHave('checkIns')
            ->with('event.organizer')
            ->get()
            ->pluck('event')
            ->filter()
            ->unique('id')
            ->filter(fn (Event $event) => $event->matchingIsActive())
            ->map(fn (Event $event) => [
                'event' => EventResource::one($event, $user),
                'checked_in_at' => null,
                'attendance_verified' => false,
                'matching_active' => $event->matchingIsActive(),
                'matching_ends_at' => optional($event->matchingEndsAt())->toIso8601String(),
                'matching' => $this->matchingState(null, $event),
            ])->values();

        // TODO(revert): Temporary UI simulation unlock — expose latest events as verified
        // so Matches UI (Events, Onboarding, Discovery) can be tested without a scanned ticket.
        if (AttendanceService::TEMP_UI_UNLOCK && $events->isEmpty()) {
            $simEvents = Event::with('organizer')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(6)
                ->get();

            $simAvailabilities = MatchAvailability::where('user_id', $user->id)
                ->whereIn('event_id', $simEvents->pluck('id'))
                ->get()
                ->keyBy('event_id');

            $events = $simEvents->map(function (Event $event) use ($simAvailabilities, $user) {
                $availability = $simAvailabilities->get($event->id);

                return [
                    'event' => EventResource::one($event, $user),
                    'checked_in_at' => now()->toIso8601String(),
                    'attendance_verified' => true,
                    'matching_active' => true,
                    'matching_ends_at' => optional($event->matchingEndsAt() ?? now()->addHours(12))->toIso8601String(),
                    'matching' => $this->matchingState($availability, $event),
                ];
            })->values();
        }

        return $this->ok('Attendance retrieved.', [
            'verified' => $events,
            'awaiting_check_in' => $awaiting,
        ]);
    }

    private function matchingState(?MatchAvailability $availability, Event $event): array
    {
        if (! AttendanceService::TEMP_UI_UNLOCK && ! $event->matchingIsActive()) {
            return [
                'state' => 'event_matching_expired',
                'opted_in' => $availability !== null,
                'has_media' => false,
                'party_type' => $availability?->party_type,
            ];
        }

        if (! $availability || $availability->status === MatchAvailability::STATUS_WITHDRAWN) {
            return [
                'state' => 'attendance_verified',
                'opted_in' => false,
                'has_media' => false,
                'party_type' => null,
            ];
        }

        $state = $availability->isDiscoverable()
            ? 'available_for_matching'
            : ($availability->hasMedia() ? 'matching_media_captured' : 'matching_onboarding_incomplete');

        return [
            'state' => $state,
            'opted_in' => true,
            'has_media' => $availability->hasMedia(),
            'party_type' => $availability->party_type,
            'note' => $availability->note,
            'interests' => $availability->interests ?? [],
            'media_type' => $availability->media_type,
            'media_expires_at' => optional($availability->media_expires_at)->toIso8601String(),
        ];
    }

    private function shapeCheckIn(TicketCheckIn $row): array
    {
        $holder = $row->relationLoaded('user') ? $row->user : $row->user()->first();
        $scanner = $row->relationLoaded('scanner') ? $row->scanner : $row->scanner()->first();

        return [
            'id' => (int) $row->id,
            'ticket_id' => (int) $row->ticket_id,
            'event_id' => (int) $row->event_id,
            'attendee' => $holder ? [
                'id' => (int) $holder->id,
                'name' => $holder->full_name,
                'username' => $holder->username,
            ] : null,
            'scanned_by' => $scanner ? [
                'id' => (int) $scanner->id,
                'name' => $scanner->full_name,
            ] : null,
            'scanned_by_role' => $row->scanned_by_role,
            'note' => $row->note,
            'checked_in_at' => optional($row->checked_in_at)->toIso8601String(),
        ];
    }
}