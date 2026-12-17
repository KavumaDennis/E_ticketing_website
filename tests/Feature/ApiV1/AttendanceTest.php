<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\OrganizerMember;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\TicketTransfer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $attendee;

    private Organizer $organizer;

    private Event $event;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['email_verified_at' => now()]);
        $this->attendee = User::factory()->create(['email_verified_at' => now()]);
        $this->organizer = Organizer::factory()->create(['user_id' => $this->owner->id]);

        // An event happening right now, so the check-in window is open.
        $this->event = Event::factory()->create([
            'organizer_id' => $this->organizer->id,
            'event_date' => now()->toDateString(),
            'start_time' => now()->subHour()->format('H:i:s'),
            'end_time' => now()->addHours(4)->format('H:i:s'),
        ]);

        $this->ticket = $this->makeTicket($this->attendee, 'SCANME000001');
    }

    private function makeTicket(User $holder, string $code, string $status = 'paid'): Ticket
    {
        $purchase = TicketPurchase::create([
            'user_id' => $holder->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'total' => 10000,
            'currency' => 'UGX',
            'status' => $status,
            'paid_at' => $status === 'paid' ? now() : null,
            'payment_method' => 'flutterwave',
        ]);

        return Ticket::create([
            'ticket_purchase_id' => $purchase->id,
            'event_id' => $this->event->id,
            'ticket_code' => $code,
            'ticket_type' => 'regular',
            'quantity' => 1,
        ]);
    }

    private function scanner(string $role = 'support'): User
    {
        $staff = User::factory()->create(['email_verified_at' => now()]);

        if ($role !== 'owner') {
            OrganizerMember::create([
                'organizer_id' => $this->organizer->id,
                'user_id' => $staff->id,
                'role' => $role,
            ]);
        }

        return $role === 'owner' ? $this->owner : $staff;
    }

    public function test_purchase_alone_does_not_verify_attendance(): void
    {
        $this->actingAs($this->attendee, 'sanctum')
            ->getJson('/api/v1/me/attendance')
            ->assertStatus(200)
            ->assertJsonPath('data.verified', [])
            ->assertJsonPath('data.awaiting_check_in.0.attendance_verified', false)
            ->assertJsonPath('data.awaiting_check_in.0.matching.state', 'attendance_verified');

        $this->assertSame(0, TicketCheckIn::count());
    }

    public function test_entrance_staff_can_check_in_a_paid_ticket(): void
    {
        $staff = $this->scanner('support');

        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => 'SCANME000001'])
            ->assertStatus(201)
            ->assertJsonPath('data.result', 'checked_in')
            ->assertJsonPath('data.check_in.attendee.id', $this->attendee->id)
            ->assertJsonPath('data.check_in.scanned_by_role', 'support');

        $this->assertSame(1, TicketCheckIn::count());
        $this->assertSame('used', $this->ticket->fresh()->status);
    }

    public function test_owner_and_editor_may_also_scan(): void
    {
        foreach (['owner', 'editor'] as $role) {
            $event = Event::factory()->create([
                'organizer_id' => $this->organizer->id,
                'event_date' => now()->toDateString(),
                'start_time' => now()->subHour()->format('H:i:s'),
                'end_time' => now()->addHours(4)->format('H:i:s'),
            ]);
            $ticket = $this->makeTicket($this->attendee, 'ROLE'.strtoupper($role));
            $ticket->update(['event_id' => $event->id]);
            $ticket->purchase->update(['event_id' => $event->id]);

            $this->actingAs($this->scanner($role), 'sanctum')
                ->postJson("/api/v1/events/{$event->id}/check-in", ['code' => $ticket->ticket_code])
                ->assertStatus(201);
        }
    }

    public function test_an_attendee_cannot_scan_their_own_ticket(): void
    {
        $this->actingAs($this->attendee, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => 'SCANME000001'])
            ->assertStatus(403);

        $this->assertSame(0, TicketCheckIn::count());
    }

    public function test_staff_of_another_organizer_cannot_scan(): void
    {
        $otherOwner = User::factory()->create(['email_verified_at' => now()]);
        $otherOrganizer = Organizer::factory()->create(['user_id' => $otherOwner->id]);
        $stranger = User::factory()->create(['email_verified_at' => now()]);
        OrganizerMember::create([
            'organizer_id' => $otherOrganizer->id,
            'user_id' => $stranger->id,
            'role' => 'support',
        ]);

        $this->actingAs($stranger, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => 'SCANME000001'])
            ->assertStatus(403);
    }

    public function test_duplicate_scan_is_rejected_and_keeps_the_first_record(): void
    {
        $staff = $this->scanner();

        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => 'SCANME000001'])
            ->assertStatus(201);

        $first = TicketCheckIn::first();

        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => 'scanme000001'])
            ->assertStatus(422)
            ->assertJsonPath('data.result', 'already_checked_in')
            ->assertJsonPath('data.previous_check_in.id', $first->id);

        $this->assertSame(1, TicketCheckIn::count());
    }

    public function test_unpaid_ticket_cannot_be_checked_in(): void
    {
        foreach (['pending', 'failed'] as $status) {
            $ticket = $this->makeTicket($this->attendee, 'UNPAID'.strtoupper($status), $status);

            $this->actingAs($this->scanner(), 'sanctum')
                ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => $ticket->ticket_code])
                ->assertStatus(422)
                ->assertJsonPath('data.result', 'unpaid');
        }

        $this->assertSame(0, TicketCheckIn::count());
    }

    public function test_unknown_code_is_rejected(): void
    {
        $this->actingAs($this->scanner(), 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => 'DOESNOTEXIST'])
            ->assertStatus(422)
            ->assertJsonPath('data.result', 'not_found');
    }

    public function test_a_code_from_another_event_cannot_be_replayed(): void
    {
        $otherEvent = Event::factory()->create([
            'organizer_id' => $this->organizer->id,
            'event_date' => now()->toDateString(),
            'start_time' => now()->subHour()->format('H:i:s'),
            'end_time' => now()->addHours(4)->format('H:i:s'),
        ]);

        $this->actingAs($this->scanner(), 'sanctum')
            ->postJson("/api/v1/events/{$otherEvent->id}/check-in", ['code' => 'SCANME000001'])
            ->assertStatus(422)
            ->assertJsonPath('data.result', 'not_found');
    }

    public function test_ticket_mid_transfer_cannot_be_checked_in(): void
    {
        $recipient = User::factory()->create(['email_verified_at' => now()]);
        TicketTransfer::create([
            'ticket_id' => $this->ticket->id,
            'sender_id' => $this->attendee->id,
            'recipient_email' => $recipient->email,
            'status' => 'pending',
            'token' => 'tok-pending',
            'expires_at' => now()->addHours(48),
        ]);

        $this->actingAs($this->scanner(), 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => 'SCANME000001'])
            ->assertStatus(422)
            ->assertJsonPath('data.result', 'transferring');
    }

    public function test_transferred_ticket_verifies_the_new_holder(): void
    {
        $recipient = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($this->attendee, 'sanctum')
            ->postJson("/api/v1/tickets/{$this->ticket->id}/transfer", [
                'recipient_email' => $recipient->email,
            ])->assertStatus(201);

        $transfer = TicketTransfer::where('ticket_id', $this->ticket->id)->first();

        $this->actingAs($recipient, 'sanctum')
            ->postJson("/api/v1/ticket-transfers/{$transfer->id}/accept")
            ->assertStatus(200);

        $this->actingAs($this->scanner(), 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => 'SCANME000001'])
            ->assertStatus(201)
            ->assertJsonPath('data.check_in.attendee.id', $recipient->id);

        $this->assertSame(0, TicketCheckIn::where('user_id', $this->attendee->id)->count());
    }

    public function test_check_in_closes_after_the_event_ends(): void
    {
        $past = Event::factory()->create([
            'organizer_id' => $this->organizer->id,
            'event_date' => now()->subDays(3)->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '12:00:00',
        ]);
        $ticket = $this->makeTicket($this->attendee, 'PASTEVENT001');
        $ticket->update(['event_id' => $past->id]);
        $ticket->purchase->update(['event_id' => $past->id]);

        $this->actingAs($this->scanner(), 'sanctum')
            ->postJson("/api/v1/events/{$past->id}/check-in", ['code' => 'PASTEVENT001'])
            ->assertStatus(422)
            ->assertJsonPath('data.result', 'window_closed');
    }

    public function test_verified_attendance_appears_in_my_attendance(): void
    {
        $this->actingAs($this->scanner(), 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => 'SCANME000001'])
            ->assertStatus(201);

        $this->actingAs($this->attendee, 'sanctum')
            ->getJson('/api/v1/me/attendance')
            ->assertStatus(200)
            ->assertJsonPath('data.verified.0.attendance_verified', true)
            ->assertJsonPath('data.verified.0.event.id', $this->event->id)
            ->assertJsonPath('data.verified.0.matching.state', 'attendance_verified')
            ->assertJsonPath('data.awaiting_check_in', []);
    }

    public function test_only_staff_can_read_the_attendance_list(): void
    {
        $this->actingAs($this->scanner(), 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => 'SCANME000001'])
            ->assertStatus(201);

        $this->actingAs($this->scanner(), 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/attendance")
            ->assertStatus(200)
            ->assertJsonPath('data.summary.checked_in', 1)
            ->assertJsonPath('data.summary.paid_tickets', 1)
            ->assertJsonPath('data.check_ins.0.attendee.id', $this->attendee->id);

        $this->actingAs($this->attendee, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/attendance")
            ->assertStatus(403);
    }

    public function test_guests_cannot_scan_or_read_attendance(): void
    {
        $this->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => 'SCANME000001'])
            ->assertStatus(401);
        $this->getJson('/api/v1/me/attendance')->assertStatus(401);
    }

    public function test_code_is_required(): void
    {
        $this->actingAs($this->scanner(), 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", [])
            ->assertStatus(422);
    }
}