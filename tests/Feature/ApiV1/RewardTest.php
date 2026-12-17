<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\ReputationEvent;
use App\Models\RewardLedger;
use App\Models\RewardRedemption;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Services\FlutterwaveService;
use App\Services\RewardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class RewardTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['email_verified_at' => now()]);
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $organizer = Organizer::factory()->create(['user_id' => $owner->id]);
        $this->event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'regular_price' => 10000,
            'regular_quantity' => 100,
            'event_date' => now()->addDays(30)->toDateString(),
        ]);
    }

    private function makePurchase(array $overrides = []): TicketPurchase
    {
        return TicketPurchase::create(array_merge([
            'user_id' => $this->user->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'total' => 10500,
            'base_total' => 10000,
            'status' => 'pending',
        ], $overrides));
    }

    private function setBalance(int $balance): void
    {
        $this->user->reward_balance = $balance;
        $this->user->save();
        $this->user->refresh();
    }

    /* ---------------------------------------------------------------- API -- */

    public function test_rewards_me_requires_auth(): void
    {
        $this->getJson('/api/v1/rewards/me')
            ->assertStatus(401)
            ->assertJsonPath('success', false);
    }

    public function test_rewards_me_returns_zero_balance_by_default(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/rewards/me')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.balance', 0)
            ->assertJsonPath('data.reputation_score', 0)
            ->assertJsonPath('data.ledger', [])
            ->assertJsonPath('data.reputation_events', []);
    }

    public function test_rewards_me_returns_earned_activity(): void
    {
        RewardService::earn($this->user, 500, 'Welcome bonus', null, null, 'seed-key');
        RewardService::recordReputation($this->user, 'ticket_purchase', 20);

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/rewards/me')
            ->assertStatus(200)
            ->assertJsonPath('data.balance', 500)
            ->assertJsonPath('data.reputation_score', 20)
            ->assertJsonPath('data.ledger.0.type', 'earn')
            ->assertJsonPath('data.ledger.0.amount', 500)
            ->assertJsonPath('data.reputation_events.0.event', 'ticket_purchase');
    }

    public function test_rewards_quote_requires_auth(): void
    {
        $this->getJson('/api/v1/rewards/quote?event_id='.$this->event->id.'&ticket_type=regular&quantity=1')
            ->assertStatus(401)
            ->assertJsonPath('success', false);
    }

    public function test_rewards_quote_caps_tokens_at_configured_percent(): void
    {
        $this->setBalance(999999);

        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/rewards/quote?event_id='.$this->event->id.'&ticket_type=regular&quantity=1&tokens_to_apply=999999');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.balance', 999999)
            ->assertJsonPath('data.cap_percent', 20);

        $totalBase = (float) $response->json('data.total_base');
        $expectedApplied = (int) floor($totalBase * 0.2);

        $this->assertSame($expectedApplied, (int) $response->json('data.tokens_applied'));
        $this->assertEqualsWithDelta(
            $totalBase - $expectedApplied,
            (float) $response->json('data.total_after_tokens'),
            0.01
        );
    }

    public function test_rewards_quote_applies_zero_tokens_when_not_requested(): void
    {
        $this->setBalance(999999);

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/rewards/quote?event_id='.$this->event->id.'&ticket_type=regular&quantity=1')
            ->assertStatus(200)
            ->assertJsonPath('data.tokens_requested', 0)
            ->assertJsonPath('data.tokens_applied', 0)
            ->assertJsonPath('data.token_discount', 0);
    }

    public function test_rewards_quote_rejects_negative_tokens(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/rewards/quote?event_id='.$this->event->id.'&ticket_type=regular&quantity=1&tokens_to_apply=-5')
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    /* ------------------------------------------------------------- service -- */

    public function test_earn_is_idempotent_by_key(): void
    {
        RewardService::earn($this->user, 500, 'Bonus', null, null, 'same-key');
        RewardService::earn($this->user, 500, 'Bonus', null, null, 'same-key');
        RewardService::earn($this->user, 500, 'Bonus', null, null, 'same-key');

        $this->user->refresh();
        $this->assertSame(500, (int) $this->user->reward_balance);
        $this->assertSame(1, RewardLedger::where('user_id', $this->user->id)->count());
    }

    public function test_spend_rejects_insufficient_balance(): void
    {
        RewardService::earn($this->user, 100, 'Seed', null, null, 'seed-1');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Insufficient reward token balance.');

        RewardService::spend($this->user, 500, 'Too much');
    }

    public function test_spend_and_reverse_roundtrip(): void
    {
        RewardService::earn($this->user, 1000, 'Seed', null, null, 'seed-2');
        $spend = RewardService::spend($this->user, 400, 'Checkout');

        $this->user->refresh();
        $this->assertSame(600, (int) $this->user->reward_balance);

        RewardService::reverseLedger($spend, 'Payment failed');
        $this->user->refresh();
        $this->assertSame(1000, (int) $this->user->reward_balance);

        // Reversing twice is a no-op (idempotency key reverse:{id}).
        RewardService::reverseLedger($spend, 'Payment failed');
        $this->user->refresh();
        $this->assertSame(1000, (int) $this->user->reward_balance);
        $this->assertSame(
            1,
            RewardLedger::where('user_id', $this->user->id)->where('type', 'reversal')->count()
        );
    }

    public function test_redeem_for_purchase_is_unique_per_purchase(): void
    {
        $this->setBalance(5000);
        $purchase = $this->makePurchase();

        RewardService::redeemForPurchase($this->user, $purchase, 500);
        RewardService::redeemForPurchase($this->user, $purchase, 500); // replayed call

        $this->user->refresh();
        $this->assertSame(4500, (int) $this->user->reward_balance);
        $this->assertSame(1, RewardRedemption::where('ticket_purchase_id', $purchase->id)->count());
        $this->assertSame(
            1,
            RewardLedger::where('user_id', $this->user->id)
                ->where('idempotency_key', 'purchase:'.$purchase->id.':tokens')
                ->count()
        );
    }

    public function test_reverse_for_purchase_restores_balance_once(): void
    {
        $this->setBalance(5000);
        $purchase = $this->makePurchase();
        RewardService::redeemForPurchase($this->user, $purchase, 500);

        $this->assertTrue(RewardService::reverseForPurchase($purchase, 'Payment failed or cancelled'));

        $this->user->refresh();
        $this->assertSame(5000, (int) $this->user->reward_balance);
        $redemption = RewardRedemption::where('ticket_purchase_id', $purchase->id)->first();
        $this->assertSame('reversed', $redemption->status);

        // Second reversal attempt finds no active redemption — balance untouched.
        $this->assertFalse(RewardService::reverseForPurchase($purchase, 'Again'));
        $this->user->refresh();
        $this->assertSame(5000, (int) $this->user->reward_balance);
    }

    public function test_earn_for_paid_purchase_is_idempotent(): void
    {
        $purchase = $this->makePurchase(['status' => 'paid', 'base_total' => 10000]);

        RewardService::earnForPaidPurchase($purchase);
        RewardService::earnForPaidPurchase($purchase); // replayed webhook

        $this->user->refresh();
        // 5% of 10000 base = 500 tokens, 20 reputation points (config/rewards.php).
        $this->assertSame(500, (int) $this->user->reward_balance);
        $this->assertSame(20, (int) $this->user->reputation_score);
        $this->assertSame(
            1,
            RewardLedger::where('user_id', $this->user->id)
                ->where('idempotency_key', 'purchase:'.$purchase->id.':earn')
                ->count()
        );
        $this->assertSame(1, ReputationEvent::where('user_id', $this->user->id)->count());
    }

    /* ------------------------------------------------------- checkout flow -- */

    public function test_initialize_with_tokens_spends_and_reduces_charge(): void
    {
        $this->setBalance(5000);

        $this->mock(FlutterwaveService::class, function ($mock) {
            $mock->shouldReceive('initializePayment')
                ->twice() // once with tokens, once for the no-tokens baseline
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
                'tokens_to_apply' => 999999, // must be capped server-side
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true);

        $purchase = TicketPurchase::find($response->json('data.purchase.id'));
        $this->assertNotNull($purchase);

        // Cap is resolved against the pre-token checkout total.
        $pricing = \App\Services\EventCheckoutPricing::computeForSelections($this->event, ['regular' => 1], null);
        $originalTotalBase = (float) $pricing['total_base'];
        $expectedApplied = (int) floor($originalTotalBase * 0.2);

        $this->user->refresh();
        $this->assertSame(5000 - $expectedApplied, (int) $this->user->reward_balance);

        $redemption = RewardRedemption::where('ticket_purchase_id', $purchase->id)->first();
        $this->assertNotNull($redemption);
        $this->assertSame($expectedApplied, (int) $redemption->amount);
        $this->assertSame('active', $redemption->status);

        // Purchase records the post-token chargeable base; charged amount
        // reflects the token discount after FX.
        $this->assertEqualsWithDelta($originalTotalBase - $expectedApplied, (float) $purchase->total_base, 0.01);
        $this->assertEqualsWithDelta($originalTotalBase - $expectedApplied, (float) $purchase->total, 0.01);

        // Without the field, no tokens are touched (existing behavior intact).
        $this->setBalance(5000);
        $response2 = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/payments/initialize', [
                'event_id' => $this->event->id,
                'email' => $this->user->email,
                'name' => 'Alice Wanda',
                'ticket_type' => 'regular',
                'quantity' => 1,
            ]);
        $response2->assertStatus(201);
        $this->user->refresh();
        $this->assertSame(5000, (int) $this->user->reward_balance);
    }

    public function test_initialize_skips_tokens_below_min_balance(): void
    {
        // Balance below the configured redemption.min_balance gate → tokens
        // cannot apply at all, checkout still succeeds without spending.
        $this->setBalance(50);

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
                'tokens_to_apply' => 100000,
            ]);

        $response->assertStatus(201);
        $this->user->refresh();
        $this->assertSame(50, (int) $this->user->reward_balance);
        $this->assertSame(0, RewardRedemption::count());
    }
}
