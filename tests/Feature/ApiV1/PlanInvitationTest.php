<?php

namespace Tests\Feature\ApiV1;

use App\Models\DailyPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Plans section of the Timeline: description/location persist, invitations are limited to
 * real friends (mutual user_follows rows), and only the invited user answers.
 */
class PlanInvitationTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $friend;
    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->me = User::factory()->create(['email_verified_at' => now()]);
        $this->friend = User::factory()->create(['email_verified_at' => now()]);
        $this->stranger = User::factory()->create(['email_verified_at' => now()]);

        $this->makeFriends($this->me, $this->friend);
    }

    private function makeFriends(User $a, User $b): void
    {
        foreach ([[$a->id, $b->id], [$b->id, $a->id]] as [$follower, $following]) {
            DB::table('user_follows')->insert([
                'follower_id' => $follower,
                'following_id' => $following,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function makeFriendsPlan(array $attributes = []): DailyPlan
    {
        return $this->makePlan(array_merge(['user_id' => $this->friend->id], $attributes));
    }

    private function makePlan(array $attributes = []): DailyPlan
    {
        return DailyPlan::create(array_merge([
            'user_id' => $this->me->id,
            'title' => 'Saturday at the lake',
            'visibility' => 'only_me',
            'sort_order' => 1,
        ], $attributes));
    }

    public function test_a_plan_keeps_its_description_and_location(): void
    {
        $response = $this->actingAs($this->me, 'sanctum')
            ->postJson('/api/v1/daily-plans', [
                'title' => 'Gabo Fish Fest',
                'description' => 'Grill, music and a lake swim.',
                'location' => 'Gaba Beach, Kampala',
                'starts_at' => '2026-12-24 18:00:00',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.plan.description', 'Grill, music and a lake swim.')
            ->assertJsonPath('data.plan.location', 'Gaba Beach, Kampala');

        $this->assertDatabaseHas('daily_plans', [
            'id' => $response->json('data.plan.id'),
            'location' => 'Gaba Beach, Kampala',
        ]);
    }

    public function test_only_friends_can_be_invited_to_a_plan(): void
    {
        $plan = $this->makePlan();

        $response = $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/daily-plans/{$plan->id}/invitations", [
                'user_ids' => [$this->friend->id, $this->stranger->id],
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.invited', [$this->friend->id])
            ->assertJsonPath('data.rejected', [$this->stranger->id]);

        $this->assertDatabaseHas('daily_plan_invitations', [
            'daily_plan_id' => $plan->id,
            'user_id' => $this->friend->id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseMissing('daily_plan_invitations', [
            'daily_plan_id' => $plan->id,
            'user_id' => $this->stranger->id,
        ]);
    }

    public function test_a_non_owner_cannot_invite_people_to_someone_elses_plan(): void
    {
        $plan = $this->makePlan();

        $this->actingAs($this->friend, 'sanctum')
            ->postJson("/api/v1/daily-plans/{$plan->id}/invitations", ['user_ids' => [$this->stranger->id]])
            ->assertStatus(403);

        $this->assertDatabaseMissing('daily_plan_invitations', ['daily_plan_id' => $plan->id]);
    }

    public function test_an_invited_friend_can_open_a_plan_that_is_otherwise_private(): void
    {
        $plan = $this->makePlan();
        $this->makeFriends($this->friend, $this->stranger);

        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/daily-plans/{$plan->id}/invitations", ['user_ids' => [$this->friend->id]])
            ->assertStatus(200);

        // The friend now sees it in their invited list and can open it.
        $this->actingAs($this->friend, 'sanctum')
            ->getJson('/api/v1/daily-plans?scope=invited')
            ->assertStatus(200)
            ->assertJsonPath('data.plans.0.id', $plan->id)
            ->assertJsonPath('data.plans.0.my_invitation_status', 'pending');

        $this->actingAs($this->friend, 'sanctum')
            ->getJson("/api/v1/daily-plans/{$plan->id}")
            ->assertStatus(200);

        // Someone outside the plan still cannot.
        $this->actingAs($this->stranger, 'sanctum')
            ->getJson("/api/v1/daily-plans/{$plan->id}")
            ->assertStatus(403);
    }

    public function test_only_the_invited_user_answers_and_the_count_follows(): void
    {
        $plan = $this->makePlan();
        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/daily-plans/{$plan->id}/invitations", ['user_ids' => [$this->friend->id]]);

        $invitation = DB::table('daily_plan_invitations')->where('daily_plan_id', $plan->id)->first();

        $this->actingAs($this->stranger, 'sanctum')
            ->postJson("/api/v1/daily-plan-invitations/{$invitation->id}/respond", ['status' => 'accepted'])
            ->assertStatus(403);

        $this->actingAs($this->friend, 'sanctum')
            ->postJson("/api/v1/daily-plan-invitations/{$invitation->id}/respond", ['status' => 'accepted'])
            ->assertStatus(200)
            ->assertJsonPath('data.invitation.status', 'accepted');

        $this->assertSame('accepted', DB::table('daily_plan_invitations')->where('id', $invitation->id)->value('status'));

        $this->actingAs($this->me, 'sanctum')
            ->getJson("/api/v1/daily-plans/{$plan->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.plan.going_count', 2)
            ->assertJsonPath('data.plan.invitations.0.status', 'accepted');
    }

    public function test_the_owner_can_revoke_an_invitation(): void
    {
        $plan = $this->makePlan();
        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/daily-plans/{$plan->id}/invitations", ['user_ids' => [$this->friend->id]]);

        $invitation = DB::table('daily_plan_invitations')->where('daily_plan_id', $plan->id)->first();

        $this->actingAs($this->friend, 'sanctum')
            ->deleteJson("/api/v1/daily-plan-invitations/{$invitation->id}")
            ->assertStatus(403);

        $this->actingAs($this->me, 'sanctum')
            ->deleteJson("/api/v1/daily-plan-invitations/{$invitation->id}")
            ->assertStatus(204);

        $this->assertDatabaseMissing('daily_plan_invitations', ['id' => $invitation->id]);
    }

    public function test_the_friends_scope_shows_only_plans_the_viewer_may_see(): void
    {
        $this->makePlan(['title' => 'My own public plan', 'visibility' => 'public']);
        $this->makeFriendsPlan(['title' => 'Public lake day', 'visibility' => 'public']);
        $this->makeFriendsPlan(['title' => 'Followers only hang', 'visibility' => 'followers']);
        $this->makeFriendsPlan(['title' => 'Secret dinner', 'visibility' => 'only_me']);
        $this->makeFriendsPlan(['title' => 'Cancelled plan', 'visibility' => 'public', 'hidden' => true]);
        $this->makePlan(['user_id' => $this->stranger->id, 'title' => 'Stranger hang', 'visibility' => 'followers']);

        $plans = $this->actingAs($this->me, 'sanctum')
            ->getJson('/api/v1/daily-plans?scope=friends')
            ->assertStatus(200)
            ->json('data.plans');

        $titles = collect($plans)->pluck('title')->all();

        $this->assertContains('Public lake day', $titles);
        $this->assertContains('Followers only hang', $titles);
        $this->assertNotContains('My own public plan', $titles);
        $this->assertNotContains('Secret dinner', $titles);
        $this->assertNotContains('Cancelled plan', $titles);
        $this->assertNotContains('Stranger hang', $titles);

        foreach ($plans as $plan) {
            $this->assertFalse($plan['is_mine']);
            $this->assertSame($this->friend->id, $plan['owner']['id']);
        }
    }

    public function test_the_friends_scope_also_lists_plans_the_viewer_was_invited_to(): void
    {
        $plan = $this->makePlan();

        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/daily-plans/{$plan->id}/invitations", ['user_ids' => [$this->friend->id]])
            ->assertStatus(200);

        $titles = collect($this->actingAs($this->friend, 'sanctum')
            ->getJson('/api/v1/daily-plans?scope=friends')
            ->assertStatus(200)
            ->json('data.plans'))->pluck('title')->all();

        // only_me would be invisible otherwise; the invitation is what grants access.
        $this->assertContains('Saturday at the lake', $titles);
    }

    public function test_creating_a_plan_can_invite_friends_in_the_same_request(): void
    {
        $response = $this->actingAs($this->me, 'sanctum')
            ->postJson('/api/v1/daily-plans', [
                'title' => 'Pre-game drinks',
                'invite_friends' => [$this->friend->id, $this->stranger->id],
            ]);

        $response->assertStatus(201);

        $planId = $response->json('data.plan.id');

        $this->assertSame(1, DB::table('daily_plan_invitations')->where('daily_plan_id', $planId)->count());
        $this->assertNotNull($response->json('data.plan.invitations'));
    }
}
