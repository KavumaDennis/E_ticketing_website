<?php

namespace Tests\Feature\ApiV1;

use App\Models\Conversation;
use App\Models\DailyPlan;
use App\Models\Event;
use App\Models\Notification;
use App\Models\Organizer;
use App\Models\Postcard;
use App\Models\Trend;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The notification centre has to describe a real activity and open the right screen, so these
 * tests follow a row from the action that creates it all the way to the payload the app reads.
 */
class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $friend;

    protected function setUp(): void
    {
        parent::setUp();

        $this->me = User::factory()->create(['email_verified_at' => now(), 'first_name' => 'Me', 'last_name' => 'Test']);
        $this->friend = User::factory()->create(['email_verified_at' => now(), 'first_name' => 'Friend', 'last_name' => 'Test']);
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

    private function postcard(User $author): Postcard
    {
        return Postcard::create([
            'user_id' => $author->id,
            'caption' => 'Sunset at the lake',
            'privacy' => 'public',
            'published_at' => now(),
            'expires_at' => now()->addMinutes(45),
        ]);
    }

    private function event(User $owner): Event
    {
        $organizer = Organizer::factory()->create(['user_id' => $owner->id]);

        return Event::factory()->create([
            'organizer_id' => $organizer->id,
            'event_name' => 'Fish Fest',
            'event_date' => now()->addWeek()->toDateString(),
        ]);
    }

    public function test_following_someone_records_an_activity_row_with_the_actor(): void
    {
        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/users/{$this->friend->id}/follow")
            ->assertStatus(200);

        $row = Notification::where('user_id', $this->friend->id)->firstOrFail();

        $this->assertSame('follow', $row->kind);
        $this->assertSame($this->me->id, (int) $row->actor_id);
        $this->assertSame(User::class, $row->related_type);
        $this->assertSame($this->me->id, (int) $row->related_id);

        // Re-tapping follow must not spam a second activity row.
        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/users/{$this->friend->id}/follow")
            ->assertStatus(200);

        $this->assertSame(1, Notification::where('user_id', $this->friend->id)->count());
    }

    public function test_the_list_exposes_actor_kind_subject_and_real_timestamps(): void
    {
        $postcard = $this->postcard($this->friend);

        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/postcards/{$postcard->id}/like")
            ->assertStatus(200);

        $response = $this->actingAs($this->friend, 'sanctum')
            ->getJson('/api/v1/notifications')
            ->assertStatus(200)
            ->assertJsonPath('data.unread_count', 1)
            ->assertJsonPath('data.notifications.0.kind', 'postcard_like')
            ->assertJsonPath('data.notifications.0.subject', 'Postcard')
            ->assertJsonPath('data.notifications.0.is_read', false)
            ->assertJsonPath('data.notifications.0.actor.id', $this->me->id)
            ->assertJsonPath('data.notifications.0.actor.full_name', 'Me Test')
            ->assertJsonPath('data.notifications.0.related_id', $postcard->id);

        // The class name stays server-side; the app only ever sees a short subject.
        $this->assertArrayNotHasKey('related_type', $response->json('data.notifications.0'));
        $this->assertNotNull($response->json('data.notifications.0.created_at'));
    }

    public function test_a_postcard_like_from_yourself_is_not_a_notification(): void
    {
        $postcard = $this->postcard($this->me);

        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/postcards/{$postcard->id}/like")
            ->assertStatus(200);

        $this->assertSame(0, Notification::where('related_type', Postcard::class)->count());
    }

    public function test_a_comment_carries_its_text_as_the_preview(): void
    {
        $postcard = $this->postcard($this->friend);

        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/postcards/{$postcard->id}/comments", ['comment' => 'Looks cold out there.'])
            ->assertStatus(201);

        $row = Notification::where('kind', 'postcard_comment')->firstOrFail();

        $this->assertSame($this->friend->id, (int) $row->user_id);
        $this->assertSame($this->me->id, (int) $row->actor_id);
        $this->assertSame('Looks cold out there.', $row->data['comment']);
        $this->assertSame($postcard->id, (int) $row->data['postcard_id']);
    }

    public function test_trend_activity_reaches_the_author_with_a_preview(): void
    {
        $trend = Trend::create(['user_id' => $this->friend->id, 'caption' => 'Nyelevela night rides']);

        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/trends/{$trend->id}/like")
            ->assertStatus(200);

        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/trends/{$trend->id}/comments", ['comment' => 'Take me next time.'])
            ->assertStatus(201);

        $kinds = Notification::where('user_id', $this->friend->id)->pluck('kind')->all();

        $this->assertContains('trend_like', $kinds);
        $this->assertContains('trend_comment', $kinds);

        $comment = Notification::where('kind', 'trend_comment')->firstOrFail();
        $this->assertSame($trend->id, (int) $comment->data['trend_id']);
        $this->assertSame('Nyelevela night rides', $comment->data['caption']);
    }

    public function test_an_event_comment_notifies_the_organizer_not_the_commenter(): void
    {
        $event = $this->event($this->friend);

        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/events/{$event->id}/comments", ['comment' => 'Is parking free?'])
            ->assertStatus(201);

        $row = Notification::where('kind', 'event_comment')->firstOrFail();

        $this->assertSame($this->friend->id, (int) $row->user_id);
        $this->assertSame($event->id, (int) $row->related_id);
        $this->assertSame('Fish Fest', $row->data['event_name']);

        $this->actingAs($this->friend, 'sanctum')
            ->postJson("/api/v1/events/{$event->id}/comments", ['comment' => 'Yes it is.'])
            ->assertStatus(201);

        $this->assertSame(1, Notification::where('kind', 'event_comment')->count());
    }

    public function test_a_plan_invitation_notifies_the_friend_with_the_plan_detail(): void
    {
        $this->makeFriends($this->me, $this->friend);

        $plan = DailyPlan::create([
            'user_id' => $this->me->id,
            'title' => 'Saturday at the lake',
            'visibility' => 'only_me',
            'sort_order' => 1,
            'starts_at' => now()->addDays(3),
        ]);

        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/daily-plans/{$plan->id}/invitations", ['user_ids' => [$this->friend->id]])
            ->assertStatus(200);

        $row = Notification::where('kind', 'plan_invitation')->firstOrFail();

        $this->assertSame($this->friend->id, (int) $row->user_id);
        $this->assertSame($this->me->id, (int) $row->actor_id);
        $this->assertSame(DailyPlan::class, $row->related_type);
        $this->assertSame('Saturday at the lake', $row->data['plan_title']);
        $this->assertSame($plan->id, (int) $row->data['plan_id']);
    }

    public function test_an_invitation_answer_reaches_the_organiser(): void
    {
        $this->makeFriends($this->me, $this->friend);

        $plan = DailyPlan::create([
            'user_id' => $this->me->id,
            'title' => 'Saturday at the lake',
            'visibility' => 'only_me',
            'sort_order' => 1,
        ]);

        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/daily-plans/{$plan->id}/invitations", ['user_ids' => [$this->friend->id]]);

        $invitation = DB::table('daily_plan_invitations')->where('daily_plan_id', $plan->id)->first();

        $this->actingAs($this->friend, 'sanctum')
            ->postJson("/api/v1/daily-plan-invitations/{$invitation->id}/respond", ['status' => 'accepted'])
            ->assertStatus(200);

        $row = Notification::where('kind', 'plan_response')->firstOrFail();

        $this->assertSame($this->me->id, (int) $row->user_id);
        $this->assertSame($this->friend->id, (int) $row->actor_id);
        $this->assertSame('accepted', $row->data['status']);
    }

    public function test_an_event_shared_in_a_direct_message_notifies_the_other_person(): void
    {
        $event = $this->event($this->me);

        $conversation = Conversation::create(['is_group' => false]);
        $conversation->participants()->createMany([
            ['user_id' => $this->me->id, 'role' => 'member'],
            ['user_id' => $this->friend->id, 'role' => 'member'],
        ]);

        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'event_recommendation',
                'event_id' => $event->id,
            ])
            ->assertStatus(201);

        $row = Notification::where('kind', 'event_recommendation')->firstOrFail();

        $this->assertSame($this->friend->id, (int) $row->user_id);
        $this->assertSame($this->me->id, (int) $row->actor_id);
        $this->assertSame(Event::class, $row->related_type);
        $this->assertSame($event->id, (int) $row->related_id);
        $this->assertSame('Fish Fest', $row->data['event_name']);
        $this->assertSame($conversation->id, (int) $row->data['conversation_id']);
    }

    public function test_a_plain_message_does_not_notify(): void
    {
        $conversation = Conversation::create(['is_group' => false]);
        $conversation->participants()->createMany([
            ['user_id' => $this->me->id, 'role' => 'member'],
            ['user_id' => $this->friend->id, 'role' => 'member'],
        ]);

        $this->actingAs($this->me, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'body' => 'hey'])
            ->assertStatus(201);

        $this->assertSame(0, Notification::whereNotNull('kind')->count());
    }

    public function test_reading_one_and_all_notifications(): void
    {
        $postcard = $this->postcard($this->friend);
        $other = $this->postcard($this->friend);

        $this->actingAs($this->me, 'sanctum')->postJson("/api/v1/postcards/{$postcard->id}/like");
        $this->actingAs($this->me, 'sanctum')->postJson("/api/v1/postcards/{$other->id}/like");

        $first = Notification::where('user_id', $this->friend->id)->orderBy('id')->first();

        $this->actingAs($this->friend, 'sanctum')
            ->postJson("/api/v1/notifications/{$first->id}/read")
            ->assertStatus(200)
            ->assertJsonPath('data.notification.is_read', true);

        $this->actingAs($this->friend, 'sanctum')
            ->getJson('/api/v1/notifications/unread-count')
            ->assertStatus(200)
            ->assertJsonPath('data.unread_count', 1);

        // The unread filter must leave the read row out.
        $this->actingAs($this->friend, 'sanctum')
            ->getJson('/api/v1/notifications?filter=unread')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.notifications');

        $this->actingAs($this->friend, 'sanctum')
            ->postJson('/api/v1/notifications/read-all')
            ->assertStatus(200)
            ->assertJsonPath('data.unread_count', 0);

        $this->assertSame(0, Notification::where('user_id', $this->friend->id)->whereNull('read_at')->count());
    }

    public function test_someone_elses_notification_is_not_readable_even_by_id(): void
    {
        $postcard = $this->postcard($this->friend);
        $this->actingAs($this->me, 'sanctum')->postJson("/api/v1/postcards/{$postcard->id}/like");

        $row = Notification::firstOrFail();
        $stranger = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($stranger, 'sanctum')->getJson("/api/v1/notifications/{$row->id}")->assertStatus(403);
        $this->actingAs($stranger, 'sanctum')->postJson("/api/v1/notifications/{$row->id}/read")->assertStatus(403);

        $this->assertNull($row->fresh()->read_at);
    }

    public function test_notifications_require_authentication(): void
    {
        $this->getJson('/api/v1/notifications')->assertStatus(401);
        $this->getJson('/api/v1/notifications/unread-count')->assertStatus(401);
    }

    public function test_a_legacy_row_still_renders_and_can_be_opened(): void
    {
        // Rows written before actor/kind existed only carry the polymorphic pointer.
        $event = $this->event($this->friend);

        $legacy = Notification::create([
            'user_id' => $this->friend->id,
            'title' => 'Ticket Transfer',
            'message' => 'Someone is transferring you a ticket.',
            'type' => 'info',
        ]);

        $notification = $this->actingAs($this->friend, 'sanctum')
            ->getJson('/api/v1/notifications')
            ->assertStatus(200)
            ->assertJsonPath('data.notifications.0.kind', null)
            ->assertJsonPath('data.notifications.0.actor', null)
            ->json('data.notifications.0');

        $this->assertSame($legacy->id, $notification['id']);
        $this->assertFalse($notification['is_read']);
        $this->assertSame('Ticket Transfer', $notification['title']);
    }
}
