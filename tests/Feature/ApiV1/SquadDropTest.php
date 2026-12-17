<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\RewardLedger;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\TicketTransfer;
use App\Models\User;
use App\Services\FlutterwaveService;
use App\Services\Marketing\SquadDropService;
use App\Services\PaymentFulfillmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class SquadDropTest extends TestCase
{
    use RefreshDatabase;

    private function makeUpcomingEvent(User $orgUser): Event
    {
        $organizer = Organizer::create([
            'user_id' => $orgUser->id,
            'business_name' => 'Sunset Crew',
            'business_email' => 'sunset-'.Str::random(4).'@akavaako.test',
        ]);

        return Event::create([
            'event_name' => 'Blankets & Wine KLA',
            'category' => 'Festival',
            'organizer_id' => $organizer->id,
            'location' => 'Kampala',
            'venue' => 'Lugogo Cricket Oval',
            'event_date' => now()->addDays(12)->toDateString(),
            'start_time' => '12:00:00',
            'end_time' => '23:00:00',
            'regular_price' => 100000,
            'regular_quantity' => 500,
        ]);
    }

    public function test_squad_drop_unlocks_perks_for_all_members_and_renders_og_landing(): void
    {
        $orgUser = User::factory()->create();
        $event = $this->makeUpcomingEvent($orgUser);

        $leader = User::factory()->create(['phone' => '256771111001']);
        $friend1 = User::factory()->create(['phone' => '256771111002']);
        $friend2 = User::factory()->create(['phone' => '256771111003']);
        $latecomer = User::factory()->create(['phone' => '256771111004']);

        Sanctum::actingAs($leader);
        $sqRes = $this->postJson("/api/v1/events/{$event->id}/squads", [
            'name' => 'Kampala Day Ones',
            'target_size' => 3,
        ])->assertCreated();

        $squadCode = $sqRes->json('data.squad.code');

        // Verify public OG referral landing page works even when only ?squad= is passed (no ?ref=)
        $this->get("/e/{$event->id}?squad={$squadCode}")
            ->assertOk()
            ->assertSee('og:title', false)
            ->assertSee('Blankets &amp; Wine KLA', false)
            ->assertSee("akavaako://event/{$event->id}", false);

        $mockFlw = Mockery::mock(FlutterwaveService::class);
        $mockFlw->shouldReceive('initializePayment')->times(3)->andReturn([
            'status' => 'success',
            'data' => ['link' => 'https://checkout.flutterwave.test/pay'],
        ]);
        $this->app->instance(FlutterwaveService::class, $mockFlw);

        foreach ([$leader, $friend1, $friend2] as $idx => $member) {
            Sanctum::actingAs($member);
            $this->postJson("/api/v1/squads/{$squadCode}/join")->assertOk();

            $init = $this->postJson('/api/v1/payments/initialize', [
                'event_id' => $event->id,
                'email' => $member->email,
                'name' => "Member {$idx}",
                'ticket_type' => 'regular',
                'quantity' => 1,
                'squad_code' => $squadCode,
            ])->assertCreated();

            $purchase = TicketPurchase::findOrFail($init->json('data.purchase.id'));
            app(PaymentFulfillmentService::class)->finalizePaid($purchase, 'FLW-SQ-'.$idx);
        }

        $this->getJson("/api/v1/squads/{$squadCode}")
            ->assertOk()
            ->assertJsonPath('data.squad.status', 'unlocked')
            ->assertJsonPath('data.squad.current_paid_count', 3);

        // Progressive Starter tier (0.30 * 5% = 1.5%) across 2 x 100,000 UGX purchases = 3,000 UGX pending.
        $this->assertEquals(3000.0, (float) $leader->fresh()->promoter_pending_balance);
        $this->assertGreaterThanOrEqual(1500, (int) $leader->fresh()->reward_balance);
        $this->assertGreaterThanOrEqual(1500, (int) $friend1->fresh()->reward_balance);
        $this->assertGreaterThanOrEqual(1500, (int) $friend2->fresh()->reward_balance);

        // Latecomer cannot free-ride an already-unlocked squad
        Sanctum::actingAs($latecomer);
        $this->postJson("/api/v1/squads/{$squadCode}/join")->assertStatus(422);

        // Existing rewarded member cannot create a second squad on the same event to farm tokens
        Sanctum::actingAs($leader);
        $this->postJson("/api/v1/events/{$event->id}/squads", [
            'name' => 'Farming Attempt',
            'target_size' => 3,
        ])->assertStatus(422);
    }

    public function test_private_squad_visibility_huddle_chat_nudge_transfers_and_full_checkin_bonus(): void
    {
        $orgUser = User::factory()->create();
        $event = $this->makeUpcomingEvent($orgUser);

        // Organizer customizes Squad Drop perks via campaign settings
        Sanctum::actingAs($orgUser);
        $this->putJson("/api/v1/events/{$event->id}/campaign", [
            'squads_enabled' => true,
            'squad_perk_tokens' => 2000,
            'squad_organizer_perk_label' => 'Fast-Track VIP Lane',
        ])->assertOk();

        $captain = User::factory()->create(['email' => 'captain@akavaako.test']);
        $mate1 = User::factory()->create(['email' => 'mate1@akavaako.test']);
        $mate2 = User::factory()->create(['email' => 'mate2@akavaako.test']);
        $outsider = User::factory()->create(['email' => 'outsider@akavaako.test']);

        // Captain buys 3 tickets upfront
        $mockFlw = Mockery::mock(FlutterwaveService::class);
        $mockFlw->shouldReceive('initializePayment')->once()->andReturn([
            'status' => 'success',
            'data' => ['link' => 'https://checkout.flutterwave.test/pay'],
        ]);
        $this->app->instance(FlutterwaveService::class, $mockFlw);

        Sanctum::actingAs($captain);
        $init = $this->postJson('/api/v1/payments/initialize', [
            'event_id' => $event->id,
            'email' => $captain->email,
            'name' => 'Captain',
            'ticket_type' => 'regular',
            'quantity' => 3,
        ])->assertCreated();

        $captainPurchase = TicketPurchase::findOrFail($init->json('data.purchase.id'));
        app(PaymentFulfillmentService::class)->finalizePaid($captainPurchase, 'FLW-CAP-3');

        // Captain creates a friends_only (private) Squad of 3
        $sqRes = $this->postJson("/api/v1/events/{$event->id}/squads", [
            'name' => 'Private VIP Crew',
            'target_size' => 3,
            'visibility' => 'friends_only',
        ])->assertCreated();

        $code = $sqRes->json('data.squad.code');
        $this->assertEquals(2000, $sqRes->json('data.squad.perk_tokens_per_member'));
        $this->assertEquals('Fast-Track VIP Lane', $sqRes->json('data.squad.organizer_perk_label'));
        $this->assertEquals(1, $sqRes->json('data.squad.current_paid_count'));

        // Outsider browsing event squads does NOT see private squad
        Sanctum::actingAs($outsider);
        $listOutsider = $this->getJson("/api/v1/events/{$event->id}/squads")->assertOk();
        $this->assertCount(0, $listOutsider->json('data.squads'));

        // Mate1 joins via direct invite code (unpaid initially)
        Sanctum::actingAs($mate1);
        $this->postJson("/api/v1/squads/{$code}/join")->assertOk();

        // Captain opens Squad Huddle group chat & nudges unpaid mate1
        Sanctum::actingAs($captain);
        $chatRes = $this->postJson("/api/v1/squads/{$code}/chat")->assertOk();
        $this->assertNotNull($chatRes->json('data.conversation_id'));

        $nudgeRes = $this->postJson("/api/v1/squads/{$code}/nudge")->assertOk();
        $this->assertEquals(1, $nudgeRes->json('data.nudged_count'));

        // Captain transfers 2 tickets to mate1 & mate2 -> accepting transfers unlocks the Squad!
        $tickets = Ticket::where('ticket_purchase_id', $captainPurchase->id)->orderBy('id')->get();
        $this->assertCount(3, $tickets);

        foreach ([[$tickets[1], $mate1], [$tickets[2], $mate2]] as [$ticketToTransfer, $recipient]) {
            $transfer = TicketTransfer::create([
                'ticket_id' => $ticketToTransfer->id,
                'sender_id' => $captain->id,
                'recipient_email' => $recipient->email,
                'token' => Str::random(40),
                'status' => 'pending',
                'expires_at' => now()->addHours(24),
            ]);

            Sanctum::actingAs($recipient);
            $this->postJson("/api/v1/ticket-transfers/{$transfer->id}/accept")->assertOk();
        }

        $this->getJson("/api/v1/squads/{$code}")
            ->assertOk()
            ->assertJsonPath('data.squad.status', 'unlocked')
            ->assertJsonPath('data.squad.current_paid_count', 3);

        // Now simulate all 3 members checking in at the gate -> triggers Full-Squad Attendance Bonus (+500 tokens)
        $balancesBeforeCheckIn = [
            $captain->id => (int) $captain->fresh()->reward_balance,
            $mate1->id => (int) $mate1->fresh()->reward_balance,
            $mate2->id => (int) $mate2->fresh()->reward_balance,
        ];

        foreach ([$captain, $mate1, $mate2] as $attendee) {
            $attendeeTicket = Ticket::whereHas('purchase', fn ($q) => $q->where('user_id', $attendee->id)->where('event_id', $event->id))->firstOrFail();
            $checkIn = TicketCheckIn::create([
                'ticket_id' => $attendeeTicket->id,
                'event_id' => $event->id,
                'user_id' => $attendee->id,
                'scanned_by_user_id' => $orgUser->id,
                'scanned_by_role' => 'owner',
                'ticket_code' => $attendeeTicket->ticket_code,
                'checked_in_at' => now(),
            ]);
            app(SquadDropService::class)->handleMemberCheckedIn($checkIn);
        }

        foreach ([$captain, $mate1, $mate2] as $attendee) {
            $this->assertTrue(
                RewardLedger::where('idempotency_key', "squad_full_checkin_ev:{$event->id}:{$attendee->id}")
                    ->where('amount', 500)
                    ->exists()
            );
            $this->assertGreaterThanOrEqual(
                $balancesBeforeCheckIn[$attendee->id] + 500,
                (int) $attendee->fresh()->reward_balance
            );
        }
    }
}
