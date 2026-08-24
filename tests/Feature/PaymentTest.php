<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['email_verified_at' => now()]);
        
        $organizerUser = User::factory()->create();
        $organizer = Organizer::factory()->create(['user_id' => $organizerUser->id]);
        
        $this->event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'regular_price' => 20000,
            'vip_price' => 50000,
            'vvip_price' => 100000,
            'regular_quantity' => 50,
            'vip_quantity' => 20,
            'vvip_quantity' => 10,
        ]);
    }

    /**
     * Test that guests are blocked from reaching the payment page.
     */
    public function test_guest_is_redirected_from_payment_page(): void
    {
        $response = $this->get(route('payment.page', [
            'event' => $this->event,
            'ticket_type' => 'regular',
            'quantity' => 2
        ]));

        $response->assertRedirect('/login');
    }

    /**
     * Test that authenticated users can view the payment page for regular tickets.
     */
    public function test_authenticated_user_can_view_payment_page(): void
    {
        $response = $this->actingAs($this->user)->get(route('payment.page', [
            'event' => $this->event,
            'ticket_type' => 'regular',
            'quantity' => 2
        ]));

        $response->assertStatus(200);
        $response->assertSee('Payment');
        $response->assertSee('Flutterwave');
        $response->assertSee($this->event->event_name);
        $response->assertSee('Regular');
    }

    /**
     * Test payment selection validation redirects back when ticket type/quantity is invalid.
     */
    public function test_payment_page_redirects_back_on_invalid_inputs(): void
    {
        // Try invalid ticket type
        $response = $this->actingAs($this->user)->get(route('payment.page', [
            'event' => $this->event,
            'ticket_type' => 'invalid-type',
            'quantity' => 2
        ]));

        $response->assertRedirect();
        $response->assertSessionHas('error', 'Please select at least one ticket.');
    }

    /**
     * Test process payment endpoint redirects correctly.
     */
    public function test_process_payment_redirects_to_checkout_page(): void
    {
        $response = $this->actingAs($this->user)->post('/payment/process', [
            'event_id' => $this->event->id,
            'ticket_type' => 'vip',
            'quantity' => 1,
            'currency' => 'UGX'
        ]);

        $response->assertRedirect(route('payment.page', [
            'event' => $this->event,
            'ticket_type' => 'vip',
            'quantity' => 1,
            'currency' => 'UGX',
        ]));
    }
}
