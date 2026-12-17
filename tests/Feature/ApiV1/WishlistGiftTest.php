<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\EventWishlistItem;
use App\Models\Organizer;
use App\Models\TicketGiftOrder;
use App\Models\User;
use App\Models\UserFollow;
use App\Services\FlutterwaveService;
use App\Services\WishlistService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class WishlistGiftTest extends TestCase
{
    use RefreshDatabase;

    private User $recipient;
    private User $follower;
    private User $stranger;
    private Event $eventA;
    private Event $eventB;

    protected function setUp(): void
    {
        parent::setUp();

        $organizerUser = User::factory()->create(['email_verified_at' => now()]);
        $organizer = Organizer::factory()->create(['user_id' => $organizerUser->id]);

        $this->recipient = User::factory()->create(['first_name' => 'Amina', 'last_name' => 'Kato']);
        $this->follower = User::factory()->create(['first_name' => 'Brian', 'last_name' => 'Okello']);
        $this->stranger = User::factory()->create(['first_name' => 'Chris', 'last_name' => 'Musa']);

        // Brian follows Amina
        UserFollow::create(['follower_id' => $this->follower->id, 'following_id' => $this->recipient->id]);

        $this->eventA = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'event_name' => 'Kampala Afrobeats Night',
            'event_date' => now()->addDays(12)->toDateString(),
            'regular_price' => 50000,
            'regular_quantity' => 100,
            'vip_price' => 120000,
            'vip_quantity' => 30,
        ]);

        $this->eventB = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'event_name' => 'Lake Victoria Sunset Cruise',
            'event_date' => now()->addDays(20)->toDateString(),
            'regular_price' => 40000,
            'regular_quantity' => 80,
        ]);
    }

    public function test_user_can_manage_wishlist_and_visibility_restricts_strangers_but_allows_followers(): void
    {
        // Recipient adds Event A to their wish list (followers-only)
        $res = $this->actingAs($this->recipient, 'sanctum')
            ->postJson('/api/v1/wishlist', [
                'event_id' => $this->eventA->id,
                'preferred_ticket_type' => 'vip',
                'desired_quantity' => 1,
                'note' => 'Dream birthday night out!',
                'visibility' => 'followers',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.item.preferred_ticket_type', 'vip')
            ->assertJsonPath('data.item.gift_bonus_tokens', 300);

        $itemId = $res->json('data.item.id');

        // Follower sees it both on the recipient's profile wishlist AND in the Friends' Wish Lists feed
        $this->actingAs($this->follower, 'sanctum')
            ->getJson("/api/v1/users/{$this->recipient->id}/wishlist")
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $itemId);

        $this->actingAs($this->follower, 'sanctum')
            ->getJson('/api/v1/wishlist/friends')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.event_id', $this->eventA->id);

        // Stranger who does not follow cannot see a followers-only wish list item
        $this->actingAs($this->stranger, 'sanctum')
            ->getJson("/api/v1/users/{$this->recipient->id}/wishlist")
            ->assertOk()
            ->assertJsonCount(0, 'data.items');

        // Owner can edit and delete their item
        $this->actingAs($this->recipient, 'sanctum')
            ->putJson("/api/v1/wishlist/{$itemId}", ['note' => 'Updated note'])
            ->assertOk()
            ->assertJsonPath('data.item.note', 'Updated note');

        $this->actingAs($this->recipient, 'sanctum')
            ->deleteJson("/api/v1/wishlist/{$itemId}")
            ->assertOk();

        $this->assertDatabaseMissing('event_wishlist_items', ['id' => $itemId]);
    }

    public function test_friend_can_gift_wishlist_event_and_another_event_in_one_order_and_earn_tokens(): void
    {
        $wishlistItem = EventWishlistItem::create([
            'user_id' => $this->recipient->id,
            'event_id' => $this->eventA->id,
            'preferred_ticket_type' => 'regular',
            'desired_quantity' => 1,
            'visibility' => 'followers',
            'status' => 'active',
        ]);

        // Quote a multi-event surprise gift: Event A (from wish list) + Event B (bonus surprise!)
        $quoteRes = $this->actingAs($this->follower, 'sanctum')
            ->postJson('/api/v1/wishlist/gifts/quote', [
                'recipient_id' => $this->recipient->id,
                'items' => [
                    ['event_id' => $this->eventA->id, 'ticket_type' => 'regular', 'quantity' => 1, 'wishlist_item_id' => $wishlistItem->id],
                    ['event_id' => $this->eventB->id, 'ticket_type' => 'regular', 'quantity' => 1],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.quote.total_quantity', 2)
            ->assertJsonPath('data.quote.estimated_tokens_to_earn.wishlist_bonus_tokens', 300);

        $expectedTotal = (float) $quoteRes->json('data.quote.total');
        $this->assertGreaterThan(0, $expectedTotal);

        // Mock Flutterwave initialize & verify
        $flwMock = Mockery::mock(FlutterwaveService::class);
        $capturedTxRef = null;
        $flwMock->shouldReceive('initializePayment')
            ->once()
            ->andReturnUsing(function (array $data) use (&$capturedTxRef) {
                $capturedTxRef = $data['tx_ref'];

                return ['status' => 'success', 'data' => ['link' => 'https://checkout.flw.test/gift']];
            });
        $flwMock->shouldReceive('verifyTransaction')
            ->once()
            ->with('FLW-TX-999')
            ->andReturnUsing(function () use (&$capturedTxRef, $expectedTotal) {
                return [
                    'status' => 'success',
                    'data' => [
                        'status' => 'successful',
                        'tx_ref' => $capturedTxRef,
                        'amount' => $expectedTotal,
                        'currency' => 'UGX',
                    ],
                ];
            });
        $this->app->instance(FlutterwaveService::class, $flwMock);

        $balanceBefore = (int) $this->follower->fresh()->reward_balance;

        // Initialize multi-event gift checkout
        $initRes = $this->actingAs($this->follower, 'sanctum')
            ->postJson('/api/v1/wishlist/gifts/checkout', [
                'recipient_id' => $this->recipient->id,
                'message' => 'Happy birthday Amina! Enjoy both shows!',
                'is_anonymous' => false,
                'items' => [
                    ['event_id' => $this->eventA->id, 'ticket_type' => 'regular', 'quantity' => 1, 'wishlist_item_id' => $wishlistItem->id],
                    ['event_id' => $this->eventB->id, 'ticket_type' => 'regular', 'quantity' => 1],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.payment_link', 'https://checkout.flw.test/gift');

        $giftOrderId = $initRes->json('data.gift_order.id');

        // Verify payment -> issues tickets directly to recipient, marks wishlist fulfilled, awards tokens to gifter!
        $this->actingAs($this->follower, 'sanctum')
            ->postJson("/api/v1/wishlist/gifts/{$giftOrderId}/verify", [
                'transaction_id' => 'FLW-TX-999',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.provider_verified', true);

        // Wishlist item is now fulfilled by Brian
        $wishlistItem->refresh();
        $this->assertSame('fulfilled', $wishlistItem->status);
        $this->assertSame(1, (int) $wishlistItem->fulfilled_quantity);
        $this->assertSame($this->follower->id, (int) $wishlistItem->fulfilled_by_user_id);

        // Recipient owns BOTH gifted tickets in GET /api/v1/tickets with gifter metadata!
        $this->actingAs($this->recipient, 'sanctum')
            ->getJson('/api/v1/tickets')
            ->assertOk()
            ->assertJsonCount(2, 'data.purchases')
            ->assertJsonPath('data.purchases.0.is_gift', true)
            ->assertJsonPath('data.purchases.0.gifted_by.id', $this->follower->id);

        // Gifter received BOTH standard purchase tokens (5% of 90,000 = 4,500) + wishlist gift bonus (300) + generous_friend badge (200) = +5,000 tokens!
        $balanceAfter = (int) $this->follower->fresh()->reward_balance;
        $this->assertGreaterThanOrEqual($balanceBefore + 4800, $balanceAfter);

        // Recipient does NOT get the gifter's purchase tokens
        $this->assertSame(0, (int) $this->recipient->fresh()->reward_balance);

        // Self-gifting is strictly blocked
        $this->actingAs($this->recipient, 'sanctum')
            ->postJson('/api/v1/wishlist/gifts/quote', [
                'recipient_id' => $this->recipient->id,
                'items' => [['event_id' => $this->eventA->id, 'ticket_type' => 'regular', 'quantity' => 1]],
            ])
            ->assertStatus(422);
    }

    public function test_free_wishlist_gift_delivers_ticket_without_token_farming(): void
    {
        $freeEvent = Event::factory()->create([
            'organizer_id' => $this->eventA->organizer_id,
            'event_name' => 'Free Open Mic',
            'event_date' => now()->addDays(5)->toDateString(),
            'regular_price' => 0,
            'regular_quantity' => 50,
        ]);

        $item = EventWishlistItem::create([
            'user_id' => $this->recipient->id,
            'event_id' => $freeEvent->id,
            'preferred_ticket_type' => 'regular',
            'desired_quantity' => 1,
            'visibility' => 'public',
        ]);

        $this->actingAs($this->follower, 'sanctum')
            ->postJson('/api/v1/wishlist/gifts/checkout', [
                'recipient_id' => $this->recipient->id,
                'message' => 'Reserved your spot!',
                'is_anonymous' => true,
                'items' => [['event_id' => $freeEvent->id, 'wishlist_item_id' => $item->id]],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.gift_order.status', 'paid')
            ->assertJsonPath('data.payment_link', null);

        // Ticket delivered to recipient anonymously
        $this->actingAs($this->recipient, 'sanctum')
            ->getJson('/api/v1/tickets')
            ->assertOk()
            ->assertJsonCount(1, 'data.purchases')
            ->assertJsonPath('data.purchases.0.is_gift', true)
            ->assertJsonPath('data.purchases.0.is_anonymous_gift', true)
            ->assertJsonPath('data.purchases.0.gifted_by', null);

        // Free gift cannot be farmed for wishlist bonus tokens
        $this->assertSame(0, (int) $this->follower->fresh()->reward_balance);
    }

    public function test_unpaid_gift_does_not_leak_to_recipient_and_callback_completes_order(): void
    {
        $item = EventWishlistItem::create([
            'user_id' => $this->recipient->id,
            'event_id' => $this->eventA->id,
            'preferred_ticket_type' => 'regular',
            'desired_quantity' => 1,
            'visibility' => 'followers',
            'occasion_type' => 'birthday',
        ]);

        $flwMock = Mockery::mock(FlutterwaveService::class);
        $capturedTxRef = null;
        $flwMock->shouldReceive('initializePayment')
            ->once()
            ->andReturnUsing(function (array $data) use (&$capturedTxRef) {
                $capturedTxRef = $data['tx_ref'];

                return ['status' => 'success', 'data' => ['link' => 'https://checkout.flw.test/gift-cb']];
            });
        $flwMock->shouldReceive('verifyTransaction')
            ->once()
            ->with('FLW-CB-123')
            ->andReturnUsing(function () use (&$capturedTxRef) {
                return [
                    'status' => 'success',
                    'data' => [
                        'status' => 'successful',
                        'tx_ref' => $capturedTxRef,
                        'amount' => 52500,
                        'currency' => 'UGX',
                    ],
                ];
            });
        $this->app->instance(FlutterwaveService::class, $flwMock);

        $initRes = $this->actingAs($this->follower, 'sanctum')
            ->postJson('/api/v1/wishlist/gifts/checkout', [
                'recipient_id' => $this->recipient->id,
                'idempotency_key' => 'gift-idemp-1',
                'items' => [['event_id' => $this->eventA->id, 'ticket_type' => 'regular', 'quantity' => 1, 'wishlist_item_id' => $item->id]],
            ])
            ->assertStatus(201);

        $giftOrderId = $initRes->json('data.gift_order.id');

        // Unpaid pending gift MUST NOT appear in recipient's My Tickets
        $this->actingAs($this->recipient, 'sanctum')
            ->getJson('/api/v1/tickets')
            ->assertOk()
            ->assertJsonCount(0, 'data.purchases');

        // Flutterwave browser callback verifies & delivers gift
        $this->get('/flutterwave/callback?status=successful&tx_ref='.$capturedTxRef.'&transaction_id=FLW-CB-123')
            ->assertOk()
            ->assertSee('Surprise Gift Delivered!');

        // Now it appears in My Tickets and wish item is no longer giftable
        $this->actingAs($this->recipient, 'sanctum')
            ->getJson('/api/v1/tickets')
            ->assertOk()
            ->assertJsonCount(1, 'data.purchases');

        $this->actingAs($this->follower, 'sanctum')
            ->getJson("/api/v1/users/{$this->recipient->id}/wishlist")
            ->assertOk()
            ->assertJsonPath('data.items.0.can_gift', false);

        // Recipient can thank the gifter
        $this->actingAs($this->recipient, 'sanctum')
            ->postJson("/api/v1/wishlist/gifts/{$giftOrderId}/thank", [
                'note' => 'Thank you so much Brian!',
            ])
            ->assertOk()
            ->assertJsonPath('data.gift_order.thank_you_note', 'Thank you so much Brian!');
    }

    public function test_chip_in_pool_enforces_privacy_and_requires_payment_verification(): void
    {
        $privateItem = EventWishlistItem::create([
            'user_id' => $this->recipient->id,
            'event_id' => $this->eventA->id,
            'preferred_ticket_type' => 'regular',
            'desired_quantity' => 1,
            'visibility' => 'private',
        ]);

        // Recipient opens a pool on their private wish
        $poolRes = $this->actingAs($this->recipient, 'sanctum')
            ->postJson("/api/v1/wishlist/{$privateItem->id}/pool", [
                'occasion_label' => 'Birthday',
            ])
            ->assertStatus(201);

        $poolId = $poolRes->json('data.pool.id');
        $targetAmount = (float) $poolRes->json('data.pool.target_amount');
        $this->assertGreaterThanOrEqual(50000, $targetAmount);

        // Stranger CANNOT see private pool in GET /api/v1/wishlist/pools
        $this->actingAs($this->stranger, 'sanctum')
            ->getJson('/api/v1/wishlist/pools')
            ->assertOk()
            ->assertJsonCount(0, 'data.pools');

        // Make it followers-visible so Brian can chip in
        $privateItem->update(['visibility' => 'followers']);

        $flwMock = Mockery::mock(FlutterwaveService::class);
        $capturedTxRef = null;
        $flwMock->shouldReceive('initializePayment')
            ->once()
            ->andReturnUsing(function (array $data) use (&$capturedTxRef) {
                $capturedTxRef = $data['tx_ref'];

                return ['status' => 'success', 'data' => ['link' => 'https://checkout.flw.test/chip']];
            });
        $flwMock->shouldReceive('verifyTransaction')
            ->once()
            ->with('FLW-CHIP-1')
            ->andReturnUsing(function () use (&$capturedTxRef, $targetAmount) {
                return [
                    'status' => 'success',
                    'data' => [
                        'status' => 'successful',
                        'tx_ref' => $capturedTxRef,
                        'amount' => $targetAmount,
                        'currency' => 'UGX',
                    ],
                ];
            });
        $this->app->instance(FlutterwaveService::class, $flwMock);

        // Cash chip-in initializes payment and does NOT mint tickets/tokens yet
        $chipRes = $this->actingAs($this->follower, 'sanctum')
            ->postJson("/api/v1/wishlist/pools/{$poolId}/contribute", [
                'amount' => $targetAmount,
                'message' => 'Happy Birthday!',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.just_funded', false)
            ->assertJsonPath('data.payment_link', 'https://checkout.flw.test/chip');

        $contributionId = $chipRes->json('data.contribution_id');
        $this->assertSame(0, (int) $this->follower->fresh()->reward_balance);

        // Verify contribution -> funds pool, issues gifted ticket with gifted_by_user_id, awards bonus tokens
        $this->actingAs($this->follower, 'sanctum')
            ->postJson("/api/v1/wishlist/pools/contributions/{$contributionId}/verify", [
                'transaction_id' => 'FLW-CHIP-1',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.just_funded', true);

        $this->assertGreaterThan(0, (int) $this->follower->fresh()->reward_balance);
        $this->actingAs($this->recipient, 'sanctum')
            ->getJson('/api/v1/tickets')
            ->assertOk()
            ->assertJsonCount(1, 'data.purchases')
            ->assertJsonPath('data.purchases.0.is_gift', true)
            ->assertJsonPath('data.purchases.0.gifted_by.id', $this->follower->id);
    }

    public function test_event_wishlist_friends_and_organizer_flash_offer(): void
    {
        EventWishlistItem::create([
            'user_id' => $this->recipient->id,
            'event_id' => $this->eventA->id,
            'preferred_ticket_type' => 'vip',
            'desired_quantity' => 1,
            'visibility' => 'followers',
        ]);

        // Brian sees Amina on event wishlist-friends
        $this->actingAs($this->follower, 'sanctum')
            ->getJson("/api/v1/events/{$this->eventA->id}/wishlist-friends")
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.user_id', $this->recipient->id);

        // Amina sees is_wishlisted = true on EventResource
        $this->actingAs($this->recipient, 'sanctum')
            ->getJson("/api/v1/events/{$this->eventA->id}")
            ->assertOk()
            ->assertJsonPath('data.event.is_wishlisted', true);

        // Organizer sends Wishlist Flash Offer
        $organizerUser = $this->eventA->organizer->user;
        $this->actingAs($organizerUser, 'sanctum')
            ->postJson("/api/v1/events/{$this->eventA->id}/marketing/wishlist-flash-offer", [
                'discount_percent' => 20,
                'duration_hours' => 2,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.discount_percent', 20)
            ->assertJsonPath('data.notified_count', 1);
    }
}
