<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\EventMarketingCampaign;
use App\Models\Organizer;
use App\Models\PromoterMilestoneClaim;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Services\FlutterwaveService;
use App\Services\Marketing\PromoterWalletService;
use App\Services\PaymentFulfillmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class PromoterMarketingTest extends TestCase
{
    use RefreshDatabase;

    private function createEventWithOrganizer(int $regularPrice = 50000): array
    {
        $orgUser = User::factory()->create(['phone' => '256771000001']);
        $organizer = Organizer::create([
            'user_id' => $orgUser->id,
            'business_name' => 'Kampala Live Studios',
            'business_email' => 'org@akavaako.test',
        ]);

        $event = Event::create([
            'event_name' => 'Nyege Hype Fest',
            'category' => 'Music',
            'organizer_id' => $organizer->id,
            'location' => 'Kampala',
            'venue' => 'Kololo Airstrip',
            'event_date' => now()->addDays(10)->toDateString(),
            'start_time' => '18:00:00',
            'end_time' => '23:59:00',
            'description' => 'Biggest fan-promoted festival in Kampala.',
            'regular_price' => $regularPrice,
            'regular_quantity' => 500,
            'vip_price' => 120000,
            'vip_quantity' => 100,
        ]);

        return [$orgUser, $organizer, $event];
    }

    public function test_universal_attribution_credits_pending_cash_tokens_milestone_and_organizer_net_earnings(): void
    {
        [$orgUser, $organizer, $event] = $this->createEventWithOrganizer(100000);

        // Organizer sets 10% commission, 300 bonus tokens, and Bring 2 Go Free milestone.
        Sanctum::actingAs($orgUser);
        $this->putJson("/api/v1/events/{$event->id}/campaign", [
            'is_enabled' => true,
            'commission_percent' => 10,
            'token_bonus_per_sale' => 300,
            'milestone_sales_target' => 2,
            'milestone_reward_type' => 'free_regular_ticket',
        ])->assertOk();

        $promoter = User::factory()->create(['phone' => '256772111222']);
        $buyer1 = User::factory()->create(['phone' => '256773333444']);
        $buyer2 = User::factory()->create(['phone' => '256774555666']);

        // Buyer 1 taps "Get Tickets" on promoter's Trend.
        Sanctum::actingAs($buyer1);
        $attrRes = $this->postJson('/api/v1/marketing/attribute', [
            'event_id' => $event->id,
            'promoter_user_id' => $promoter->id,
            'source_type' => 'trend',
            'source_id' => 99,
        ])->assertCreated();

        $attributionId = $attrRes->json('data.attribution_id');
        $this->assertNotNull($attributionId);

        // Mock Flutterwave so initialize succeeds.
        $mockFlw = Mockery::mock(FlutterwaveService::class);
        $mockFlw->shouldReceive('initializePayment')->twice()->andReturn([
            'status' => 'success',
            'data' => ['link' => 'https://checkout.flutterwave.test/pay'],
        ]);
        $this->app->instance(FlutterwaveService::class, $mockFlw);

        // Buyer 1 initializes & pays for 1 regular ticket (UGX 100,000 base_total).
        $init1 = $this->postJson('/api/v1/payments/initialize', [
            'event_id' => $event->id,
            'email' => $buyer1->email,
            'name' => 'Buyer One',
            'ticket_type' => 'regular',
            'quantity' => 1,
            'attribution_id' => $attributionId,
        ])->assertCreated();

        $purchase1 = TicketPurchase::findOrFail($init1->json('data.purchase.id'));
        $this->assertEquals($promoter->id, $purchase1->referred_by_user_id);

        app(PaymentFulfillmentService::class)->finalizePaid($purchase1, 'FLW-REF-1');

        $promoter->refresh();
        // 10% of 100,000 = UGX 10,000 pending cash; +300 ecosystem tokens.
        $this->assertEquals(10000.0, (float) $promoter->promoter_pending_balance);
        $this->assertEquals(0.0, (float) $promoter->promoter_cash_balance);
        $this->assertEquals(300, (int) $promoter->reward_balance);
        $this->assertDatabaseMissing('promoter_milestone_claims', ['event_id' => $event->id, 'user_id' => $promoter->id]);

        // Buyer 2 buys 1 ticket using promoter's referral code directly -> hits milestone (2 tickets)!
        Sanctum::actingAs($buyer2);
        $init2 = $this->postJson('/api/v1/payments/initialize', [
            'event_id' => $event->id,
            'email' => $buyer2->email,
            'name' => 'Buyer Two',
            'ticket_type' => 'regular',
            'quantity' => 1,
            'referral_code' => $promoter->ensureReferralCode(),
        ])->assertCreated();

        $purchase2 = TicketPurchase::findOrFail($init2->json('data.purchase.id'));
        app(PaymentFulfillmentService::class)->finalizePaid($purchase2, 'FLW-REF-2');

        $promoter->refresh();
        $this->assertEquals(20000.0, (float) $promoter->promoter_pending_balance);
        $this->assertEquals(600, (int) $promoter->reward_balance);

        // Milestone auto-issued a free ticket to the promoter!
        $claim = PromoterMilestoneClaim::where('event_id', $event->id)->where('user_id', $promoter->id)->first();
        $this->assertNotNull($claim);
        $this->assertEquals(1, TicketPurchase::where('id', $claim->ticket_purchase_id)->where('status', 'paid')->count());

        // Organizer net earnings subtract promoter commission (200,000 gross - 20,000 commissions = 180,000).
        $this->assertEquals(180000.0, $organizer->fresh()->getTotalEarnings());
    }

    public function test_anti_self_referral_and_same_phone_blocked(): void
    {
        [, , $event] = $this->createEventWithOrganizer(50000);
        $promoter = User::factory()->create(['phone' => '256778000111']);
        $altAccountSamePhone = User::factory()->create(['phone' => '0778000111']);

        $mockFlw = Mockery::mock(FlutterwaveService::class);
        $mockFlw->shouldReceive('initializePayment')->twice()->andReturn([
            'status' => 'success',
            'data' => ['link' => 'https://checkout.flutterwave.test/pay'],
        ]);
        $this->app->instance(FlutterwaveService::class, $mockFlw);

        // Self-referral attempt
        Sanctum::actingAs($promoter);
        $resSelf = $this->postJson('/api/v1/payments/initialize', [
            'event_id' => $event->id,
            'email' => $promoter->email,
            'name' => 'Self Buyer',
            'ticket_type' => 'regular',
            'quantity' => 1,
            'referral_code' => $promoter->ensureReferralCode(),
        ])->assertCreated();

        $pSelf = TicketPurchase::findOrFail($resSelf->json('data.purchase.id'));
        $this->assertNull($pSelf->referred_by_user_id);

        // Same-phone secondary account attempt
        Sanctum::actingAs($altAccountSamePhone);
        $resSamePhone = $this->postJson('/api/v1/payments/initialize', [
            'event_id' => $event->id,
            'email' => $altAccountSamePhone->email,
            'name' => 'Alt Buyer',
            'ticket_type' => 'regular',
            'quantity' => 1,
            'referral_code' => $promoter->ensureReferralCode(),
        ])->assertCreated();

        $pSamePhone = TicketPurchase::findOrFail($resSamePhone->json('data.purchase.id'));
        $this->assertNull($pSamePhone->referred_by_user_id);
    }

    public function test_promoter_clearing_momo_cashout_admin_refund_and_token_conversion(): void
    {
        [, , $event] = $this->createEventWithOrganizer(100000);
        $promoter = User::factory()->create(['phone' => '256772222333']);
        $buyer = User::factory()->create(['phone' => '256775555666']);
        $admin = User::factory()->create(['is_admin' => true]);

        // Give promoter a paid attributed sale whose clearing time already elapsed.
        $purchase = TicketPurchase::create([
            'user_id' => $buyer->id,
            'event_id' => $event->id,
            'referred_by_user_id' => $promoter->id,
            'ticket_type' => 'regular',
            'quantity' => 3,
            'base_total' => 300000,
            'service_fee' => 15000,
            'total' => 315000,
            'total_base' => 315000,
            'currency' => 'UGX',
            'base_currency' => 'UGX',
            'payment_method' => 'flutterwave',
            'external_id' => 'fly-test-clear',
            'status' => 'pending',
        ]);

        app(PaymentFulfillmentService::class)->finalizePaid($purchase, 'FLW-CLR');

        // Default campaign 5% of 300,000 = UGX 15,000 pending.
        $this->assertEquals(15000.0, (float) $promoter->fresh()->promoter_pending_balance);

        // Fast-forward clearing timestamp and view promoter dashboard -> auto-clears!
        $purchase->update(['commission_clears_at' => now()->subMinute()]);

        Sanctum::actingAs($promoter);
        $dash = $this->getJson('/api/v1/promoter/dashboard')->assertOk();
        $this->assertEquals(15000.0, (float) $dash->json('data.wallet.cash_balance_ugx'));
        $this->assertEquals(0.0, (float) $dash->json('data.wallet.pending_balance_ugx'));

        // Convert UGX 2,000 to ecosystem tokens with +10% bonus (= 2,200 tokens).
        $beforeTokens = (int) $promoter->fresh()->reward_balance;
        $conv = $this->postJson('/api/v1/promoter/convert-tokens', ['amount' => 2000])->assertOk();
        $this->assertEquals(2200, (int) $conv->json('data.tokens_credited'));
        $this->assertEquals(13000.0, (float) $promoter->fresh()->promoter_cash_balance);
        $this->assertEquals($beforeTokens + 2200, (int) $promoter->fresh()->reward_balance);

        // Request MoMo payout of UGX 10,000 -> debits cash balance to 3,000.
        $payoutRes = $this->postJson('/api/v1/promoter/payouts', [
            'amount' => 10000,
            'channel' => 'mtn_momo',
            'phone' => '0772222333',
        ])->assertCreated();
        $payoutId = $payoutRes->json('data.payout.id');
        $this->assertEquals(3000.0, (float) $promoter->fresh()->promoter_cash_balance);

        // Admin rejects payout -> atomically refunds UGX 10,000 back to 13,000.
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/promoter-payouts/{$payoutId}/decide", [
            'status' => 'rejected',
            'admin_note' => 'Unregistered MoMo line',
        ])->assertOk();

        $this->assertEquals(13000.0, (float) $promoter->fresh()->promoter_cash_balance);
    }

    public function test_organizer_analytics_and_one_tap_reward_fan(): void
    {
        [$orgUser, , $event] = $this->createEventWithOrganizer(80000);
        $fan = User::factory()->create(['phone' => '256779000111']);
        $buyer = User::factory()->create(['phone' => '256779000222']);

        $purchase = TicketPurchase::create([
            'user_id' => $buyer->id,
            'event_id' => $event->id,
            'referred_by_user_id' => $fan->id,
            'ticket_type' => 'regular',
            'quantity' => 2,
            'base_total' => 160000,
            'service_fee' => 8000,
            'total' => 168000,
            'total_base' => 168000,
            'currency' => 'UGX',
            'base_currency' => 'UGX',
            'payment_method' => 'flutterwave',
            'external_id' => 'fly-org-ana',
            'status' => 'pending',
        ]);
        app(PaymentFulfillmentService::class)->finalizePaid($purchase, 'FLW-ANA');

        Sanctum::actingAs($orgUser);
        $analytics = $this->getJson("/api/v1/events/{$event->id}/marketing/analytics")->assertOk();
        $this->assertEquals(2, (int) $analytics->json('data.summary.fan_driven_tickets'));
        $this->assertEquals(160000.0, (float) $analytics->json('data.summary.fan_driven_revenue_ugx'));
        $this->assertCount(1, $analytics->json('data.top_promoters'));

        // Organizer sends 1-tap complimentary VIP ticket to top promoter
        $this->postJson("/api/v1/events/{$event->id}/marketing/reward-fan", [
            'user_id' => $fan->id,
            'reward_type' => 'free_ticket',
            'ticket_tier' => 'vip',
            'note' => 'MVP Promoter!',
        ])->assertCreated();

        $this->assertDatabaseHas('ticket_purchases', [
            'user_id' => $fan->id,
            'event_id' => $event->id,
            'ticket_type' => 'vip',
            'payment_method' => 'organizer_comp',
            'status' => 'paid',
        ]);
    }
}
