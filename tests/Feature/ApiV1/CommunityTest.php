<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\EventCommunity;
use App\Models\Organizer;
use App\Models\TicketPurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommunityTest extends TestCase
{
    use RefreshDatabase;

    private User $organizerUser;
    private Organizer $organizer;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizerUser = User::factory()->create(['email_verified_at' => now()]);
        $this->organizer = Organizer::factory()->create(['user_id' => $this->organizerUser->id]);
        $this->event = Event::factory()->create([
            'organizer_id' => $this->organizer->id,
            'event_date' => now()->addDays(10)->toDateString(),
        ]);
    }

    public function test_event_creation_provisions_a_community_and_organiser_admin(): void
    {
        $community = $this->community();

        $this->assertNotNull($community->conversation_id);
        $this->assertDatabaseHas('conversation_participants', [
            'conversation_id' => $community->conversation_id,
            'user_id' => $this->organizerUser->id,
            'role' => 'admin',
        ]);
    }

    public function test_buying_a_ticket_does_not_join_the_community(): void
    {
        $buyer = User::factory()->create();
        $this->paidPurchase($buyer);

        $this->assertDatabaseMissing('conversation_participants', [
            'conversation_id' => $this->community()->conversation_id,
            'user_id' => $buyer->id,
        ]);

        $this->actingAs($buyer, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/community")
            ->assertOk()
            ->assertJsonPath('data.community.is_member', false)
            ->assertJsonPath('data.community.can_join', true)
            ->assertJsonPath('data.community.latest_message', null);
    }

    public function test_joining_requires_a_paid_ticket(): void
    {
        $outsider = User::factory()->create();

        $this->actingAs($outsider, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/community/join")
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        $buyer = User::factory()->create();
        $this->paidPurchase($buyer);

        $this->actingAs($buyer, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/community/join")
            ->assertOk()
            ->assertJsonPath('data.community.is_member', true);

        $this->assertDatabaseHas('conversation_participants', [
            'conversation_id' => $this->community()->conversation_id,
            'user_id' => $buyer->id,
            'role' => 'member',
        ]);
    }

    public function test_joining_twice_pays_the_community_reward_once(): void
    {
        $buyer = User::factory()->create();
        $this->paidPurchase($buyer);

        $balanceBefore = (int) $buyer->fresh()->reward_balance;

        $this->actingAs($buyer, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/community/join")
            ->assertOk();

        $this->actingAs($buyer, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/community/join")
            ->assertOk();

        $this->assertSame(1, \App\Models\RewardAward::where('rule_key', 'community_join')
            ->where('user_id', $buyer->id)
            ->count());

        $this->assertSame($balanceBefore + 50, (int) $buyer->fresh()->reward_balance);
    }

    public function test_only_members_can_post_in_a_community(): void
    {
        $buyer = User::factory()->create();
        $this->paidPurchase($buyer);
        $this->actingAs($buyer, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/community/join")
            ->assertOk();

        $conversationId = $this->community()->conversation_id;

        $this->actingAs($buyer, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversationId}/messages", [
                'type' => 'text',
                'body' => 'Hello community!',
            ])
            ->assertStatus(201);

        $this->actingAs($buyer, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/community")
            ->assertOk()
            ->assertJsonPath('data.community.latest_message.body', 'Hello community!');

        $outsider = User::factory()->create();

        $this->actingAs($outsider, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversationId}/messages", [
                'type' => 'text',
                'body' => 'Let me in.',
            ])
            ->assertStatus(403);
    }

    public function test_announcement_only_blocks_members_but_not_the_organiser(): void
    {
        $buyer = User::factory()->create();
        $this->paidPurchase($buyer);
        $this->actingAs($buyer, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/community/join")
            ->assertOk();

        $this->actingAs($this->organizerUser, 'sanctum')
            ->putJson("/api/v1/events/{$this->event->id}/community/settings", [
                'announcement_only' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.community.announcement_only', true);

        $conversationId = $this->community()->conversation_id;

        $this->actingAs($buyer, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversationId}/messages", [
                'type' => 'text',
                'body' => 'Can I still talk?',
            ])
            ->assertStatus(403);

        $this->actingAs($this->organizerUser, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversationId}/messages", [
                'type' => 'text',
                'body' => 'Doors open at 7pm.',
            ])
            ->assertStatus(201);
    }

    public function test_communities_tab_lists_purchased_events(): void
    {
        $buyer = User::factory()->create();
        $this->paidPurchase($buyer);

        $this->actingAs($buyer, 'sanctum')
            ->getJson('/api/v1/communities')
            ->assertOk()
            ->assertJsonPath('data.counts.upcoming', 1)
            ->assertJsonPath('data.upcoming.0.is_member', false)
            ->assertJsonPath('data.upcoming.0.can_join', true);
    }

    private function paidPurchase(User $buyer, string $type = 'regular'): TicketPurchase
    {
        return TicketPurchase::create([
            'user_id' => $buyer->id,
            'event_id' => $this->event->id,
            'ticket_type' => $type,
            'quantity' => 1,
            'total' => 1000,
            'base_total' => 1000,
            'phone' => '0700000000',
            'reference_id' => 'ref-'.uniqid(),
            'status' => 'paid',
            'paid_at' => now(),
        ]);
    }

    private function community(): EventCommunity
    {
        return EventCommunity::where('event_id', $this->event->id)->firstOrFail();
    }
}
