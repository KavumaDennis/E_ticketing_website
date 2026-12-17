<?php

namespace Tests\Feature\ApiV1;

use App\Models\AchievementDefinition;
use App\Models\Event;
use App\Models\EventCommunity;
use App\Models\EventRecommendation;
use App\Models\Organizer;
use App\Models\RewardAward;
use App\Models\RewardLedger;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Models\UserAchievement;
use App\Services\AchievementService;
use App\Services\EventCommunityService;
use App\Services\LeaderboardService;
use App\Services\RewardEngine;
use App\Services\RewardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RewardsEngineTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $organizerUser = User::factory()->create();
        $organizer = Organizer::factory()->create(['user_id' => $organizerUser->id]);
        $this->event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'event_date' => now()->addDays(3)->toDateString(),
        ]);
    }

    public function test_paid_purchase_earns_the_configured_share_once(): void
    {
        $buyer = User::factory()->create();

        $purchase = $this->paidPurchase($buyer, 2000);

        $buyer->refresh();
        $this->assertSame(100, (int) $buyer->reward_balance);
        $this->assertSame(20, (int) $buyer->reputation_score);
        $this->assertSame(1, RewardLedger::where('user_id', $buyer->id)->where('type', 'earn')->count());

        RewardService::earnForPaidPurchase($purchase->fresh());

        $this->assertSame(1, RewardLedger::where('user_id', $buyer->id)->where('type', 'earn')->count());
        $this->assertSame(100, (int) $buyer->fresh()->reward_balance);
    }

    public function test_verified_check_in_awards_attendance_and_a_badge_once(): void
    {
        $holder = User::factory()->create();

        $checkIn = $this->checkIn($holder);

        $this->assertDatabaseHas('reward_awards', ['user_id' => $holder->id, 'rule_key' => 'attendance_first']);
        $this->assertDatabaseHas('reward_awards', ['user_id' => $holder->id, 'rule_key' => 'attendance_repeat']);

        $definition = AchievementDefinition::where('key', 'first_experience')->firstOrFail();
        $this->assertDatabaseHas('user_achievements', [
            'user_id' => $holder->id,
            'achievement_id' => $definition->id,
        ]);

        $awards = RewardAward::where('user_id', $holder->id)->count();
        $balance = (int) $holder->fresh()->reward_balance;

        RewardEngine::evaluateAttendance($holder->fresh(), $checkIn);

        $this->assertSame($awards, RewardAward::where('user_id', $holder->id)->count());
        $this->assertSame($balance, (int) $holder->fresh()->reward_balance);
    }

    public function test_a_recommendation_converts_when_the_recipient_buys(): void
    {
        $referrer = User::factory()->create();
        $recipient = User::factory()->create();

        $recommendation = EventRecommendation::create([
            'event_id' => $this->event->id,
            'referrer_id' => $referrer->id,
            'recipient_id' => $recipient->id,
        ]);

        $this->paidPurchase($recipient, 1000);

        $this->assertNotNull($recommendation->fresh()->converted_at);
        $this->assertDatabaseHas('reward_awards', [
            'user_id' => $referrer->id,
            'rule_key' => 'recommendation_converted',
        ]);
        $this->assertDatabaseHas('reward_awards', [
            'user_id' => $referrer->id,
            'rule_key' => 'recommendation_share',
        ]);
    }

    public function test_meaningful_community_participation_is_awarded_once(): void
    {
        $member = User::factory()->create();
        $community = EventCommunityService::ensureForEvent($this->event);
        EventCommunityService::join($community, $member);

        foreach (range(1, 10) as $index) {
            DB::table('messages')->insert([
                'conversation_id' => $community->conversation_id,
                'sender_id' => $member->id,
                'body' => 'Message '.$index,
                'type' => 'text',
                'created_at' => $index <= 5 ? now() : now()->subDay(),
                'updated_at' => now(),
            ]);
        }

        RewardEngine::evaluateCommunityMessage($member, $community->conversation);

        $this->assertDatabaseHas('reward_awards', [
            'user_id' => $member->id,
            'rule_key' => 'community_contribution_10',
        ]);

        $awards = RewardAward::where('user_id', $member->id)->where('rule_key', 'community_contribution_10')->count();

        RewardEngine::evaluateCommunityMessage($member, $community->conversation);

        $this->assertSame($awards, RewardAward::where('user_id', $member->id)
            ->where('rule_key', 'community_contribution_10')
            ->count());
    }

    public function test_leaderboards_exclude_users_who_opted_out(): void
    {
        $leader = User::factory()->create(['reputation_score' => 500, 'show_on_leaderboards' => true]);
        $runnerUp = User::factory()->create(['reputation_score' => 400, 'show_on_leaderboards' => true]);
        $hidden = User::factory()->create(['reputation_score' => 900, 'show_on_leaderboards' => false]);

        $board = LeaderboardService::leaderboard($leader, 'reputation', 'all');

        $this->assertCount(2, $board['leaders']);
        $this->assertSame($leader->id, $board['leaders'][0]['user']['id']);
        $this->assertSame($runnerUp->id, $board['leaders'][1]['user']['id']);
        $this->assertNotContains($hidden->id, collect($board['leaders'])->pluck('user.id'));
    }

    public function test_leaderboards_support_friends_following_and_followers_scopes(): void
    {
        $me = User::factory()->create(['reputation_score' => 300, 'show_on_leaderboards' => true]);
        $friend = User::factory()->create(['reputation_score' => 500, 'show_on_leaderboards' => true]);
        $followingOnly = User::factory()->create(['reputation_score' => 450, 'show_on_leaderboards' => true]);
        $followerOnly = User::factory()->create(['reputation_score' => 600, 'show_on_leaderboards' => true]);
        $stranger = User::factory()->create(['reputation_score' => 999, 'show_on_leaderboards' => true]);

        // Mutual friend
        \App\Models\UserFollow::create(['follower_id' => $me->id, 'following_id' => $friend->id]);
        \App\Models\UserFollow::create(['follower_id' => $friend->id, 'following_id' => $me->id]);
        // One-way following
        \App\Models\UserFollow::create(['follower_id' => $me->id, 'following_id' => $followingOnly->id]);
        // One-way follower
        \App\Models\UserFollow::create(['follower_id' => $followerOnly->id, 'following_id' => $me->id]);

        $friendsRes = $this->actingAs($me, 'sanctum')
            ->getJson('/api/v1/rewards/leaderboards?category=reputation&period=all&scope=friends')
            ->assertOk()
            ->assertJsonPath('data.scope', 'friends')
            ->assertJsonPath('data.circle_count', 1)
            ->assertJsonPath('data.me.rank', 2);

        $friendBoardIds = collect($friendsRes->json('data.leaders'))->pluck('user.id')->all();
        $this->assertSame([$friend->id, $me->id], $friendBoardIds);
        $this->assertNotContains($stranger->id, $friendBoardIds);

        $followingRes = $this->actingAs($me, 'sanctum')
            ->getJson('/api/v1/rewards/leaderboards?category=reputation&period=all&scope=following')
            ->assertOk()
            ->assertJsonPath('data.scope', 'following')
            ->assertJsonPath('data.circle_count', 2)
            ->assertJsonPath('data.me.rank', 3);

        $this->assertSame(
            [$friend->id, $followingOnly->id, $me->id],
            collect($followingRes->json('data.leaders'))->pluck('user.id')->all()
        );

        $followersRes = $this->actingAs($me, 'sanctum')
            ->getJson('/api/v1/rewards/leaderboards?category=reputation&period=all&scope=followers')
            ->assertOk()
            ->assertJsonPath('data.scope', 'followers')
            ->assertJsonPath('data.circle_count', 2)
            ->assertJsonPath('data.me.rank', 3);

        $this->assertSame(
            [$followerOnly->id, $friend->id, $me->id],
            collect($followersRes->json('data.leaders'))->pluck('user.id')->all()
        );
    }

    public function test_rewards_dashboard_reports_stored_values_and_configurable_rules(): void
    {
        $buyer = User::factory()->create();
        $this->paidPurchase($buyer, 2000);

        $this->actingAs($buyer, 'sanctum')
            ->getJson('/api/v1/rewards/me')
            ->assertOk()
            ->assertJsonPath('data.balance', 100)
            ->assertJsonPath('data.reputation_score', 20)
            ->assertJsonPath('data.level.key', 'newcomer')
            ->assertJsonPath('data.leaderboard_listed', true);

        $rules = $this->actingAs($buyer, 'sanctum')
            ->getJson('/api/v1/rewards/me')
            ->json('data.rules');

        $this->assertNotEmpty($rules);
        $this->assertContains('attendance_first', collect($rules)->pluck('key')->all());
    }

    public function test_achievement_catalogue_is_seeded_from_config(): void
    {
        AchievementService::definitions();

        $this->assertGreaterThan(0, AchievementDefinition::count());
        $this->assertDatabaseHas('achievement_definitions', ['key' => 'first_experience']);
    }

    private function paidPurchase(User $buyer, float $baseTotal): TicketPurchase
    {
        return TicketPurchase::create([
            'user_id' => $buyer->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'total' => $baseTotal,
            'base_total' => $baseTotal,
            'phone' => '0700000000',
            'reference_id' => 'ref-'.uniqid(),
            'status' => 'paid',
            'paid_at' => now(),
        ]);
    }

    private function checkIn(User $holder): TicketCheckIn
    {
        $purchase = $this->paidPurchase($holder, 1000);

        $ticket = Ticket::create([
            'ticket_purchase_id' => $purchase->id,
            'event_id' => $this->event->id,
            'ticket_code' => 'TICKET-'.uniqid(),
            'ticket_type' => 'regular',
            'quantity' => 1,
        ]);

        return TicketCheckIn::create([
            'ticket_id' => $ticket->id,
            'event_id' => $this->event->id,
            'user_id' => $holder->id,
            'scanned_by_role' => 'owner',
            'ticket_code' => $ticket->ticket_code,
            'checked_in_at' => now(),
        ]);
    }
}
