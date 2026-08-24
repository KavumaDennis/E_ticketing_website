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

class TicketTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Organizer $organizer;
    private Event $event;
    private TicketPurchase $purchase;
    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->user = User::factory()->create(['email_verified_at' => now()]);
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $this->organizer = Organizer::factory()->create(['user_id' => $owner->id]);
        $this->event = Event::factory()->create([
            'organizer_id' => $this->organizer->id,
            'event_name' => 'Test Event',
            'event_date' => now()->addDays(20)->toDateString(),
        ]);

        $this->purchase = TicketPurchase::create([
            'user_id' => $this->user->id,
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
            'ticket_purchase_id' => $this->purchase->id,
            'event_id' => $this->event->id,
            'ticket_code' => 'TEST123456',
            'ticket_type' => 'regular',
            'quantity' => 1,
        ]);
    }

    public function test_index_requires_auth(): void
    {
        $response = $this->getJson('/api/v1/tickets');

        $response->assertStatus(401)
            ->assertJsonPath('success', false);
    }

    public function test_index_returns_own_tickets(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/tickets');

        $response->assertStatus(200)
            ->assertJsonPath('data.purchases.0.id', $this->purchase->id)
            ->assertJsonPath('data.purchases.0.status', 'paid');
    }

    public function test_show_ticket_requires_ownership(): void
    {
        $otherUser = User::factory()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($otherUser, 'sanctum')
            ->getJson("/api/v1/tickets/{$this->ticket->id}");

        $response->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_show_returns_own_ticket(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/tickets/{$this->ticket->id}");

        $response->assertStatus(200)
            ->assertJsonPath('data.ticket.ticket_code', 'TEST123456');
    }

    public function test_transfer_requires_ownership(): void
    {
        $otherUser = User::factory()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($otherUser, 'sanctum')
            ->postJson("/api/v1/tickets/{$this->ticket->id}/transfer", [
                'recipient_email' => 'recipient@example.com',
            ]);

        $response->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_transfer_creates_pending_transfer(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/tickets/{$this->ticket->id}/transfer", [
                'recipient_email' => 'recipient@example.com',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.transfer.status', 'pending');

        $this->assertDatabaseHas('ticket_transfers', [
            'ticket_id' => $this->ticket->id,
            'sender_id' => $this->user->id,
            'status' => 'pending',
        ]);
    }

    public function test_transfer_validation_requires_email(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/tickets/{$this->ticket->id}/transfer", []);

        $response->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_cancel_transfer_requires_sender(): void
    {
        $otherUser = User::factory()->create(['email_verified_at' => now()]);
        $transfer = TicketTransfer::create([
            'ticket_id' => $this->ticket->id,
            'sender_id' => $this->user->id,
            'recipient_email' => 'r@example.com',
            'status' => 'pending',
            'token' => 'sometoken123',
        ]);

        $response = $this->actingAs($otherUser, 'sanctum')
            ->deleteJson("/api/v1/ticket-transfers/{$transfer->id}");

        $response->assertStatus(403)
            ->assertJsonPath('success', false);
    }
}