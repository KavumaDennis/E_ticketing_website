<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Services\FlutterwaveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Organizer $organizer;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['email_verified_at' => now()]);
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $this->organizer = Organizer::factory()->create(['user_id' => $owner->id]);
        $this->event = Event::factory()->create([
            'organizer_id' => $this->organizer->id,
            'regular_price' => 10000,
            'regular_quantity' => 100,
            'event_date' => now()->addDays(30)->toDateString(),
        ]);
    }

    public function test_quote_requires_auth(): void
    {
        $response = $this->getJson('/api/v1/payments/quote?event_id='.$this->event->id);

        $response->assertStatus(401)
            ->assertJsonPath('success', false);
    }

    public function test_quote_computes_price(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/payments/quote?event_id='.$this->event->id.'&ticket_type=regular&quantity=2');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['quote' => ['total', 'currency', 'total_quantity']]])
            ->assertJsonPath('data.quote.total_quantity', 2);
    }

    public function test_quote_requires_at_least_one_ticket(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/payments/quote?event_id='.$this->event->id);

        $response->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_initialize_payment_requires_auth(): void
    {
        $response = $this->postJson('/api/v1/payments/initialize', [
            'event_id' => $this->event->id,
            'email' => $this->user->email,
            'name' => 'Alice',
        ]);

        $response->assertStatus(401)
            ->assertJsonPath('success', false);
    }

    public function test_initialize_creates_pending_purchase_and_returns_link(): void
    {
        $this->mock(FlutterwaveService::class, function ($mock) {
            $mock->shouldReceive('initializePayment')
                ->once()
                ->andReturn([
                    'status' => 'success',
                    'data' => ['link' => 'https://checkout.flutterwave.com/pay/fake'],
                ]);
        });

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/payments/initialize', [
                'event_id' => $this->event->id,
                'email' => $this->user->email,
                'name' => 'Alice Wanda',
                'ticket_type' => 'regular',
                'quantity' => 1,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.payment_link', 'https://checkout.flutterwave.com/pay/fake')
            ->assertJsonPath('data.purchase.status', 'pending');

        $this->assertDatabaseHas('ticket_purchases', [
            'user_id' => $this->user->id,
            'event_id' => $this->event->id,
            'status' => 'pending',
            'payment_method' => 'flutterwave',
        ]);
    }

    public function test_initialize_validation_fails_without_tickets(): void
    {
        $this->mock(FlutterwaveService::class, function ($mock) {
            $mock->shouldReceive('initializePayment')->never();
        });

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/payments/initialize', [
                'event_id' => $this->event->id,
                'email' => $this->user->email,
                'name' => 'Bob',
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_payment_status_requires_ownership(): void
    {
        $purchase = TicketPurchase::create([
            'user_id' => $this->user->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'total' => 10000,
            'status' => 'pending',
            'payment_method' => 'flutterwave',
        ]);

        $otherUser = User::factory()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($otherUser, 'sanctum')
            ->getJson("/api/v1/payments/{$purchase->id}");

        $response->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_payment_status_returns_owner(): void
    {
        $purchase = TicketPurchase::create([
            'user_id' => $this->user->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'vip',
            'quantity' => 2,
            'total' => 50000,
            'currency' => 'UGX',
            'status' => 'paid',
            'payment_method' => 'flutterwave',
            'paid_at' => now(),
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/payments/{$purchase->id}");

        $response->assertStatus(200)
            ->assertJsonPath('data.purchase.status', 'paid')
            ->assertJsonPath('data.purchase.ticket_type', 'vip');
    }
}