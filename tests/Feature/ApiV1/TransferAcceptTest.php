<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\Ticket;
use App\Models\TicketPurchase;
use App\Models\TicketTransfer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TransferAcceptTest extends TestCase
{
    use RefreshDatabase;

    private User $sender;

    private User $recipient;

    private Event $event;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->sender = User::factory()->create(['email_verified_at' => now()]);
        $this->recipient = User::factory()->create(['email_verified_at' => now()]);

        $owner = User::factory()->create(['email_verified_at' => now()]);
        $organizer = Organizer::factory()->create(['user_id' => $owner->id]);
        $this->event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'event_date' => now()->addDays(20)->toDateString(),
        ]);

        $purchase = TicketPurchase::create([
            'user_id' => $this->sender->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'total' => 10000,
            'currency' => 'UGX',
            'status' => 'paid',
            'paid_at' => now(),
            'payment_method' => 'flutterwave',
        ]);

        $this->ticket = Ticket::create([
            'ticket_purchase_id' => $purchase->id,
            'event_id' => $this->event->id,
            'ticket_code' => 'TRANSFERME1',
            'ticket_type' => 'regular',
            'quantity' => 1,
        ]);
    }

    private function makeTransfer(string $status = 'pending'): TicketTransfer
    {
        return TicketTransfer::create([
            'ticket_id' => $this->ticket->id,
            'sender_id' => $this->sender->id,
            'recipient_email' => $this->recipient->email,
            'status' => $status,
            'token' => 'tok-'.uniqid(),
            'expires_at' => now()->addHours(48),
        ]);
    }

    public function test_transfer_sets_48h_expiry(): void
    {
        $response = $this->actingAs($this->sender, 'sanctum')
            ->postJson("/api/v1/tickets/{$this->ticket->id}/transfer", [
                'recipient_email' => $this->recipient->email,
            ]);

        $response->assertStatus(201);
        $this->assertNotNull($response->json('data.transfer.expires_at'));
    }

    public function test_recipient_can_accept_transfer(): void
    {
        $transfer = $this->makeTransfer();

        $this->actingAs($this->recipient, 'sanctum')
            ->postJson("/api/v1/ticket-transfers/{$transfer->id}/accept")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->ticket->refresh();
        $this->assertSame((int) $this->recipient->id, (int) $this->ticket->purchase->user_id);
        $this->assertSame('accepted', $transfer->fresh()->status);
    }

    public function test_non_recipient_cannot_accept(): void
    {
        $transfer = $this->makeTransfer();
        $stranger = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($stranger, 'sanctum')
            ->postJson("/api/v1/ticket-transfers/{$transfer->id}/accept")
            ->assertStatus(403);
    }

    public function test_recipient_can_decline_transfer(): void
    {
        $transfer = $this->makeTransfer();

        $this->actingAs($this->recipient, 'sanctum')
            ->postJson("/api/v1/ticket-transfers/{$transfer->id}/decline")
            ->assertStatus(200);

        $this->assertSame('declined', $transfer->fresh()->status);
        $this->assertSame((int) $this->sender->id, (int) $this->ticket->fresh()->purchase->user_id);
    }

    public function test_expired_transfer_rejected(): void
    {
        $transfer = $this->makeTransfer();
        $transfer->update(['expires_at' => now()->subHour()]);

        $this->actingAs($this->recipient, 'sanctum')
            ->postJson("/api/v1/ticket-transfers/{$transfer->id}/accept")
            ->assertStatus(422);

        $this->assertSame('expired', $transfer->fresh()->status);
    }

    public function test_double_accept_prevented(): void
    {
        $transfer = $this->makeTransfer();

        $this->actingAs($this->recipient, 'sanctum')
            ->postJson("/api/v1/ticket-transfers/{$transfer->id}/accept")
            ->assertStatus(200);

        $this->actingAs($this->recipient, 'sanctum')
            ->postJson("/api/v1/ticket-transfers/{$transfer->id}/accept")
            ->assertStatus(422);
    }

    public function test_attendees_lists_opted_in_only(): void
    {
        // Opting in now requires a verified check-in; record the door scan directly
        // because this event is 20 days out and the scanning window is not open yet.
        \App\Models\TicketCheckIn::create([
            'ticket_id' => $this->ticket->id,
            'event_id' => $this->event->id,
            'user_id' => $this->sender->id,
            'scanned_by_user_id' => $this->event->organizer->user_id,
            'scanned_by_role' => 'owner',
            'ticket_code' => $this->ticket->ticket_code,
            'checked_in_at' => now(),
        ]);

        $this->actingAs($this->sender, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/availability", [
                'party_type' => 'solo',
            ]);

        $response = $this->actingAs($this->sender, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/attendees");

        $response->assertStatus(200)
            ->assertJsonPath('data.total_tickets_sold', 1)
            ->assertJsonPath('data.opted_in_count', 1);
    }
}
