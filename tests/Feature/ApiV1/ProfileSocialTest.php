<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Models\UserFollow;
use App\Services\RewardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileSocialTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    private User $profile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->viewer = User::factory()->create(['email_verified_at' => now(), 'dm_privacy_mode' => true]);
        $this->profile = User::factory()->create(['email_verified_at' => now(), 'dm_privacy_mode' => true]);
    }

    private function follow(User $follower, User $following): void
    {
        UserFollow::create(['follower_id' => $follower->id, 'following_id' => $following->id]);
    }

    private function event(array $overrides = []): Event
    {
        $owner = User::factory()->create();
        $organizer = Organizer::factory()->create(['user_id' => $owner->id]);

        return Event::factory()->create(array_merge(['organizer_id' => $organizer->id], $overrides));
    }

    private function ticketFor(User $holder, Event $event, string $code): Ticket
    {
        $purchase = TicketPurchase::create([
            'user_id' => $holder->id,
            'event_id' => $event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'total' => 10000,
            'currency' => 'UGX',
            'status' => 'paid',
            'paid_at' => now(),
            'payment_method' => 'flutterwave',
        ]);

        return Ticket::create([
            'ticket_purchase_id' => $purchase->id,
            'event_id' => $event->id,
            'ticket_code' => $code,
            'ticket_type' => 'regular',
            'quantity' => 1,
        ]);
    }

    public function test_a_bearer_token_on_the_public_profile_route_reports_the_relationship(): void
    {
        $mutual = User::factory()->create();
        $this->follow($this->viewer, $this->profile);
        $this->follow($this->viewer, $mutual);
        $this->follow($mutual, $this->profile);

        // Sanctum::actingAs does not switch the default guard, so this exercises the real
        // bearer path a phone takes on a public route.
        Sanctum::actingAs($this->viewer, [], 'sanctum');
        $this->app['auth']->shouldUse('web');

        $this->getJson("/api/v1/users/{$this->profile->id}")
            ->assertOk()
            ->assertJsonPath('data.relationship.is_self', false)
            ->assertJsonPath('data.relationship.is_following', true)
            ->assertJsonPath('data.relationship.is_followed_by', false)
            ->assertJsonPath('data.relationship.can_message', true)
            ->assertJsonPath('data.relationship.mutual_followers_count', 1)
            ->assertJsonPath('data.relationship.mutual_followers.0.id', $mutual->id)
            ->assertJsonPath('data.stats.followers_count', 2)
            ->assertJsonPath('data.user.email', null);
    }

    public function test_viewing_your_own_profile_is_flagged_and_includes_your_email(): void
    {
        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/users/{$this->viewer->id}")
            ->assertOk()
            ->assertJsonPath('data.relationship.is_self', true)
            ->assertJsonPath('data.relationship.can_message', false)
            ->assertJsonPath('data.user.email', $this->viewer->email);
    }

    public function test_dm_privacy_and_blocks_are_reflected_in_can_message(): void
    {
        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/users/{$this->profile->id}")
            ->assertJsonPath('data.relationship.can_message', false);

        $this->follow($this->viewer, $this->profile);
        $this->profile->blockedUsers()->attach($this->viewer->id);

        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/users/{$this->profile->id}")
            ->assertJsonPath('data.relationship.is_blocked_by', true)
            ->assertJsonPath('data.relationship.can_message', false)
            ->assertJsonPath('data.stats.events_attended_count', 0);
    }

    public function test_anonymous_viewers_still_get_the_public_profile(): void
    {
        $this->getJson("/api/v1/users/{$this->profile->id}")
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->profile->id)
            ->assertJsonPath('data.relationship.is_following', false);
    }

    public function test_attended_events_come_from_check_ins_not_purchases(): void
    {
        $attended = $this->event(['event_name' => 'Scanned In', 'event_date' => now()->subDays(3)->toDateString()]);
        $boughtOnly = $this->event(['event_name' => 'Never Showed', 'event_date' => now()->subDays(2)->toDateString()]);

        $ticket = $this->ticketFor($this->profile, $attended, 'ATT000000001');
        $this->ticketFor($this->profile, $boughtOnly, 'ATT000000002');
        TicketCheckIn::create([
            'ticket_id' => $ticket->id,
            'event_id' => $attended->id,
            'user_id' => $this->profile->id,
            'ticket_code' => $ticket->ticket_code,
            'scanned_by_role' => 'owner',
            'checked_in_at' => now()->subDays(3),
        ]);

        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/users/{$this->profile->id}/events?status=attended")
            ->assertOk()
            ->assertJsonCount(1, 'data.events')
            ->assertJsonPath('data.events.0.id', $attended->id)
            ->assertJsonPath('data.restricted', false);

        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/users/{$this->profile->id}")
            ->assertJsonPath('data.stats.events_attended_count', 1);
    }

    public function test_upcoming_plans_are_only_visible_to_the_user_and_mutual_followers(): void
    {
        $future = $this->event(['event_name' => 'Next Week', 'event_date' => now()->addWeek()->toDateString()]);
        $this->ticketFor($this->profile, $future, 'UPC000000001');

        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/users/{$this->profile->id}/events?status=upcoming")
            ->assertOk()
            ->assertJsonPath('data.restricted', true)
            ->assertJsonCount(0, 'data.events');

        $this->follow($this->viewer, $this->profile);
        $this->follow($this->profile, $this->viewer);

        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/users/{$this->profile->id}/events?status=upcoming")
            ->assertJsonPath('data.restricted', false)
            ->assertJsonPath('data.events.0.id', $future->id);

        $this->actingAs($this->profile, 'sanctum')
            ->getJson("/api/v1/users/{$this->profile->id}/events?status=upcoming")
            ->assertJsonPath('data.events.0.id', $future->id);
    }

    public function test_profile_rewards_show_rank_to_everyone_and_balance_only_to_the_owner(): void
    {
        $leader = User::factory()->create();
        $leader->forceFill(['reputation_score' => 90])->save();
        $this->profile->forceFill(['reputation_score' => 40])->save();
        RewardService::earn($this->profile, 120, 'Ticket purchase', null, null, 'test-earn-1');

        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/users/{$this->profile->id}/rewards")
            ->assertOk()
            ->assertJsonPath('data.rank', 2)
            ->assertJsonPath('data.reputation_score', 40)
            ->assertJsonMissingPath('data.balance')
            ->assertJsonMissingPath('data.history');

        $this->actingAs($this->profile, 'sanctum')
            ->getJson("/api/v1/users/{$this->profile->id}/rewards")
            ->assertOk()
            ->assertJsonPath('data.balance', 120)
            ->assertJsonPath('data.total_earned', 120)
            ->assertJsonPath('data.history.0.amount', 120);

        $this->actingAs($this->viewer, 'sanctum')
            ->getJson('/api/v1/rewards/leaderboard')
            ->assertOk()
            ->assertJsonPath('data.leaders.0.user.id', $leader->id)
            ->assertJsonPath('data.leaders.1.rank', 2)
            ->assertJsonPath('data.me.rank', null);
    }

    public function test_the_client_cannot_write_its_own_balance_through_the_profile_update(): void
    {
        $this->actingAs($this->profile, 'sanctum')
            ->putJson("/api/v1/users/{$this->profile->id}", ['reward_balance' => 999999, 'reputation_score' => 999])
            ->assertOk();

        $this->profile->refresh();
        $this->assertSame(0, (int) $this->profile->reward_balance);
        $this->assertSame(0, (int) $this->profile->reputation_score);
    }

    public function test_follower_lists_carry_the_viewers_follow_state(): void
    {
        $fan = User::factory()->create();
        $this->follow($fan, $this->profile);
        $this->follow($this->viewer, $fan);

        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/users/{$this->profile->id}/followers")
            ->assertOk()
            ->assertJsonPath('data.users.0.id', $fan->id)
            ->assertJsonPath('data.users.0.is_following', true);
    }

    public function test_blocking_severs_follows_and_closes_the_profile_both_ways(): void
    {
        $this->follow($this->viewer, $this->profile);
        $this->follow($this->profile, $this->viewer);

        $this->actingAs($this->viewer, 'sanctum')
            ->postJson("/api/v1/users/{$this->profile->id}/block")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('user_blocks', [
            'blocker_id' => $this->viewer->id,
            'blocked_id' => $this->profile->id,
        ]);
        $this->assertDatabaseMissing('user_follows', ['follower_id' => $this->viewer->id, 'following_id' => $this->profile->id]);
        $this->assertDatabaseMissing('user_follows', ['follower_id' => $this->profile->id, 'following_id' => $this->viewer->id]);

        // Neither side can message or see the other's activity now.
        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/users/{$this->profile->id}")
            ->assertOk()
            ->assertJsonPath('data.relationship.has_blocked', true)
            ->assertJsonPath('data.relationship.can_message', false);

        $this->actingAs($this->profile, 'sanctum')
            ->getJson("/api/v1/users/{$this->viewer->id}")
            ->assertOk()
            ->assertJsonPath('data.relationship.is_blocked_by', true)
            ->assertJsonPath('data.relationship.can_message', false);

        // Unblocking restores access but does not recreate the follows that were removed.
        $this->actingAs($this->viewer, 'sanctum')
            ->deleteJson("/api/v1/users/{$this->profile->id}/block")
            ->assertOk();

        $this->assertDatabaseMissing('user_blocks', [
            'blocker_id' => $this->viewer->id,
            'blocked_id' => $this->profile->id,
        ]);
        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/users/{$this->profile->id}")
            ->assertJsonPath('data.relationship.has_blocked', false)
            ->assertJsonPath('data.relationship.is_following', false);
    }

    public function test_a_user_cannot_block_themselves(): void
    {
        $this->actingAs($this->viewer, 'sanctum')
            ->postJson("/api/v1/users/{$this->viewer->id}/block")
            ->assertStatus(422);
    }
}
