<?php

namespace Tests\Feature\ApiV1;

use App\Models\Conversation;
use App\Models\Event;
use App\Models\EventComment;
use App\Models\Organizer;
use App\Models\PayoutRequest;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\TicketTransfer;
use App\Models\User;
use App\Models\UserFollow;
use App\Services\FlutterwaveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SecurityAndFulfillmentAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;
    private User $organizerUser;
    private Organizer $organizer;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->buyer = User::factory()->create(['email_verified_at' => now()]);
        $this->organizerUser = User::factory()->create(['email_verified_at' => now()]);
        $this->organizer = Organizer::factory()->create(['user_id' => $this->organizerUser->id]);
        $this->event = Event::factory()->create([
            'organizer_id' => $this->organizer->id,
            'event_name' => 'Kampala Night',
            'event_date' => now()->addDays(15)->toDateString(),
            'regular_price' => 20000,
            'regular_quantity' => 5,
            'vip_price' => null,
            'vip_quantity' => null,
            'vvip_price' => null,
            'vvip_quantity' => null,
        ]);
    }

    public function test_mobile_payment_initialize_passes_redirect_url_and_verify_issues_tickets_once(): void
    {
        $capturedRedirect = null;

        $this->mock(FlutterwaveService::class, function ($mock) use (&$capturedRedirect) {
            $mock->shouldReceive('initializePayment')
                ->once()
                ->andReturnUsing(function (array $data) use (&$capturedRedirect) {
                    $capturedRedirect = $data['redirect_url'] ?? null;

                    return [
                        'status' => 'success',
                        'data' => ['link' => 'https://checkout.flutterwave.com/pay/test-ok'],
                    ];
                });

            $mock->shouldReceive('verifyTransaction')
                ->once()
                ->with('flw-tx-100')
                ->andReturnUsing(function () {
                    $purchase = TicketPurchase::latest('id')->firstOrFail();

                    return [
                        'status' => 'success',
                        'data' => [
                            'status' => 'successful',
                            'tx_ref' => $purchase->external_id,
                            'amount' => (float) $purchase->total,
                            'currency' => $purchase->currency,
                        ],
                    ];
                });
        });

        $init = $this->actingAs($this->buyer, 'sanctum')
            ->postJson('/api/v1/payments/initialize', [
                'event_id' => $this->event->id,
                'email' => $this->buyer->email,
                'name' => 'Buyer Name',
                'ticket_type' => 'regular',
                'quantity' => 2,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.purchase.status', 'pending');

        $this->assertNotEmpty($capturedRedirect);
        $purchaseId = $init->json('data.purchase.id');

        $this->actingAs($this->buyer, 'sanctum')
            ->postJson("/api/v1/payments/{$purchaseId}/verify", ['transaction_id' => 'flw-tx-100'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.provider_verified', true)
            ->assertJsonCount(2, 'data.tickets');

        // Re-verifying must be idempotent and never create duplicate tickets.
        $this->actingAs($this->buyer, 'sanctum')
            ->postJson("/api/v1/payments/{$purchaseId}/verify", ['transaction_id' => 'flw-tx-100'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonCount(2, 'data.tickets');

        $this->assertSame(2, Ticket::where('ticket_purchase_id', $purchaseId)->count());
    }

    public function test_checkout_blocks_unconfigured_tier_past_event_and_over_capacity(): void
    {
        // Unconfigured VIP tier (price/quantity null) must be rejected — cannot buy free VIP.
        $this->actingAs($this->buyer, 'sanctum')
            ->postJson('/api/v1/payments/initialize', [
                'event_id' => $this->event->id,
                'email' => $this->buyer->email,
                'name' => 'Buyer',
                'ticket_type' => 'vip',
                'quantity' => 1,
            ])
            ->assertStatus(422);

        // Over-capacity (regular_quantity = 5, requesting 6) must be rejected.
        $this->actingAs($this->buyer, 'sanctum')
            ->postJson('/api/v1/payments/initialize', [
                'event_id' => $this->event->id,
                'email' => $this->buyer->email,
                'name' => 'Buyer',
                'ticket_type' => 'regular',
                'quantity' => 6,
            ])
            ->assertStatus(422);

        // Past event must be rejected.
        $past = Event::factory()->create([
            'organizer_id' => $this->organizer->id,
            'event_date' => now()->subDays(2)->toDateString(),
            'regular_price' => 10000,
            'regular_quantity' => 20,
        ]);

        $this->actingAs($this->buyer, 'sanctum')
            ->postJson('/api/v1/payments/initialize', [
                'event_id' => $past->id,
                'email' => $this->buyer->email,
                'name' => 'Buyer',
                'ticket_type' => 'regular',
                'quantity' => 1,
            ])
            ->assertStatus(422);
    }

    public function test_flutterwave_webhook_verifies_signature_and_fulfills_purchase(): void
    {
        config(['services.flutterwave.webhook_secret' => 'test-secret-hash']);

        $purchase = TicketPurchase::create([
            'user_id' => $this->buyer->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'base_total' => 20000,
            'service_fee' => 1000,
            'total' => 21000,
            'currency' => 'UGX',
            'status' => 'pending',
            'payment_method' => 'flutterwave',
            'external_id' => 'fly-webhook-ref-1',
        ]);

        $this->mock(FlutterwaveService::class, function ($mock) use ($purchase) {
            $mock->shouldReceive('verifyTransaction')
                ->once()
                ->with('tx-999')
                ->andReturn([
                    'status' => 'success',
                    'data' => [
                        'status' => 'successful',
                        'tx_ref' => $purchase->external_id,
                        'amount' => 21000,
                        'currency' => 'UGX',
                    ],
                ]);
        });

        $this->postJson('/api/v1/webhooks/flutterwave', [
            'data' => ['id' => 'tx-999', 'tx_ref' => 'fly-webhook-ref-1'],
        ])->assertStatus(401);

        $this->withHeader('verif-hash', 'test-secret-hash')
            ->postJson('/api/v1/webhooks/flutterwave', [
                'data' => ['id' => 'tx-999', 'tx_ref' => 'fly-webhook-ref-1'],
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $this->assertSame('paid', $purchase->fresh()->status);
        $this->assertSame(1, Ticket::where('ticket_purchase_id', $purchase->id)->count());
    }

    public function test_boost_and_tier_callbacks_reject_forged_tx_ref_and_underpayment(): void
    {
        $this->mock(FlutterwaveService::class, function ($mock) {
            $mock->shouldReceive('verifyTransaction')
                ->twice()
                ->with('cheap-tx')
                ->andReturn([
                    'status' => 'success',
                    'data' => [
                        'status' => 'successful',
                        'tx_ref' => 'fly-ticket-1000',
                        'amount' => 1000,
                        'currency' => 'UGX',
                    ],
                ]);
        });

        $this->actingAs($this->organizerUser)
            ->get("/boost/callback?status=successful&transaction_id=cheap-tx&tx_ref=boost-{$this->event->id}-30_days-forged")
            ->assertRedirect(route('user.dashboard.overview'));

        $this->assertFalse((bool) $this->event->fresh()->is_boosted);

        $this->actingAs($this->organizerUser)
            ->get("/organizer/tier/callback?status=successful&transaction_id=cheap-tx&tx_ref=tier-{$this->organizer->id}-elite-forged")
            ->assertRedirect(route('organizer.create'));

        $this->assertNotSame('elite', $this->organizer->fresh()->tier);
    }

    public function test_email_verify_requires_valid_signature_and_blocks_cross_user_bypass(): void
    {
        $victim = User::factory()->create(['email_verified_at' => null]);
        $attacker = User::factory()->create(['email_verified_at' => now()]);
        $hash = sha1($victim->email);

        $this->actingAs($attacker, 'sanctum')
            ->getJson("/api/v1/auth/email/verify/{$victim->id}/{$hash}")
            ->assertStatus(403);

        $this->assertNull($victim->fresh()->email_verified_at);
    }

    public function test_suspended_user_and_expired_password_reset_are_rejected(): void
    {
        $this->buyer->forceFill(['status' => 'suspended'])->save();

        $this->actingAs($this->buyer, 'sanctum')
            ->getJson('/api/v1/auth/me')
            ->assertStatus(403);

        $user = User::factory()->create(['email_verified_at' => now()]);
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => Hash::make('expired-token-123'),
            'created_at' => now()->subHours(3),
        ]);

        $this->postJson('/api/v1/auth/password/reset', [
            'email' => $user->email,
            'token' => 'expired-token-123',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertStatus(422);
    }

    public function test_web_ticket_routes_require_auth_and_ownership(): void
    {
        $purchase = TicketPurchase::create([
            'user_id' => $this->buyer->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'total' => 20000,
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        // Unauthenticated guest must be redirected to login (not shown the ticket!).
        $this->get("/ticket/view/{$purchase->id}")->assertRedirect();

        // Another logged-in user must receive 403.
        $other = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($other)->get("/ticket/view/{$purchase->id}")->assertStatus(403);
    }

    public function test_payout_pending_requests_reserve_available_balance(): void
    {
        TicketPurchase::create([
            'user_id' => $this->buyer->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'base_total' => 50000,
            'total' => 52500,
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $this->actingAs($this->organizerUser)
            ->post('/organizer/payouts/request', ['amount' => 40000, 'payment_method' => 'momo'])
            ->assertRedirect();

        $this->assertSame(10000.0, (float) $this->organizer->fresh()->getAvailableBalance());

        // Second request for 20,000 must fail because only 10,000 remains after pending payout.
        $this->actingAs($this->organizerUser)
            ->post('/organizer/payouts/request', ['amount' => 20000, 'payment_method' => 'momo'])
            ->assertSessionHasErrors('amount');

        $this->assertSame(1, PayoutRequest::where('organizer_id', $this->organizer->id)->count());
    }

    public function test_ticket_transfer_prevents_double_count_revokes_sender_eligibility_and_blocks_reward_farming(): void
    {
        $recipient = User::factory()->create(['email_verified_at' => now()]);

        $purchase = TicketPurchase::create([
            'user_id' => $this->buyer->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'base_total' => 20000,
            'total' => 21000,
            'status' => 'paid',
            'paid_at' => now(),
            'payment_method' => 'flutterwave',
        ]);

        $ticket = Ticket::create([
            'ticket_purchase_id' => $purchase->id,
            'event_id' => $this->event->id,
            'ticket_code' => 'UNIQUECODE99',
            'ticket_type' => 'regular',
            'quantity' => 1,
        ]);

        $transfer = TicketTransfer::create([
            'ticket_id' => $ticket->id,
            'sender_id' => $this->buyer->id,
            'recipient_email' => $recipient->email,
            'status' => 'pending',
            'token' => 'tok-audit-1',
            'expires_at' => now()->addHours(48),
        ]);

        $repBefore = (int) $recipient->reputation_score;

        $this->actingAs($recipient, 'sanctum')
            ->postJson("/api/v1/ticket-transfers/{$transfer->id}/accept")
            ->assertOk();

        // Total sold must remain 1, not 2!
        $this->assertSame(1, $this->event->fresh()->soldTicketCount());
        // Organizer earnings remain 20,000.
        $this->assertSame(20000.0, (float) $this->organizer->fresh()->getTotalEarnings());
        // Transfer acceptance must NOT farm purchase reputation.
        $this->assertSame($repBefore, (int) $recipient->fresh()->reputation_score);

        // Sender lost their only ticket -> cannot join event community; recipient can.
        $this->actingAs($this->buyer, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/community/join")
            ->assertStatus(403);

        $this->actingAs($recipient, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/community/join")
            ->assertOk();

        // Checked-in ticket cannot be transferred again.
        TicketCheckIn::create([
            'ticket_id' => $ticket->id,
            'event_id' => $this->event->id,
            'user_id' => $recipient->id,
            'scanned_by_user_id' => $this->organizerUser->id,
            'scanned_by_role' => 'owner',
            'ticket_code' => $ticket->ticket_code,
            'checked_in_at' => now(),
        ]);

        $this->actingAs($recipient, 'sanctum')
            ->postJson("/api/v1/tickets/{$ticket->id}/transfer", [
                'recipient_email' => $this->buyer->email,
            ])
            ->assertStatus(422);
    }

    public function test_conversation_block_requires_participation_and_severs_follows(): void
    {
        $alice = User::factory()->create(['email_verified_at' => now()]);
        $bob = User::factory()->create(['email_verified_at' => now()]);
        $outsider = User::factory()->create(['email_verified_at' => now()]);

        UserFollow::create(['follower_id' => $alice->id, 'following_id' => $bob->id]);
        UserFollow::create(['follower_id' => $bob->id, 'following_id' => $alice->id]);

        $conv = Conversation::create(['is_group' => false]);
        $conv->participants()->createMany([
            ['user_id' => $alice->id, 'role' => 'member'],
            ['user_id' => $bob->id, 'role' => 'member'],
        ]);

        // Outsider cannot block via someone else's conversation.
        $this->actingAs($outsider, 'sanctum')
            ->postJson("/api/v1/conversations/{$conv->id}/block")
            ->assertStatus(403);

        // Participant can block and follows are severed both ways.
        $this->actingAs($alice, 'sanctum')
            ->postJson("/api/v1/conversations/{$conv->id}/block")
            ->assertOk();

        $this->assertFalse($alice->isFollowing($bob->id));
        $this->assertFalse($bob->isFollowing($alice->id));
    }

    public function test_organizer_mine_returns_owned_events_and_real_stats_and_event_comment_like_works(): void
    {
        TicketPurchase::create([
            'user_id' => $this->buyer->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'regular',
            'quantity' => 2,
            'base_total' => 40000,
            'total' => 42000,
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $this->actingAs($this->organizerUser, 'sanctum')
            ->getJson('/api/v1/organizer')
            ->assertOk()
            ->assertJsonPath('data.stats.events_count', 1)
            ->assertJsonPath('data.stats.tickets_sold', 2)
            ->assertJsonPath('data.stats.total_revenue', 40000)
            ->assertJsonCount(1, 'data.events');

        $comment = EventComment::create([
            'event_id' => $this->event->id,
            'user_id' => $this->buyer->id,
            'comment' => 'Can not wait!',
        ]);

        $this->actingAs($this->organizerUser, 'sanctum')
            ->postJson("/api/v1/event-comments/{$comment->id}/like")
            ->assertOk()
            ->assertJsonPath('data.is_liked', true)
            ->assertJsonPath('data.likes_count', 1);
    }
}
