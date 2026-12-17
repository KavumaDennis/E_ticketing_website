<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\EventMatch;
use App\Models\Notification;
use App\Models\Organizer;
use App\Models\Ticket;
use App\Models\TicketPurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Every matching interaction has to reach the existing notification centre with the
 * right actor and enough ids to navigate. Covers the notification half of the spec.
 */
class MatchNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->owner = User::factory()->create(['email_verified_at' => now()]);
        $organizer = Organizer::factory()->create(['user_id' => $this->owner->id]);
        $this->event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'event_name' => 'Notify Event',
            'event_date' => now()->toDateString(),
            'start_time' => now()->subHour()->format('H:i:s'),
            'end_time' => now()->addHours(6)->format('H:i:s'),
        ]);
    }

    private function user(): User
    {
        return User::factory()->create(['email_verified_at' => now()]);
    }

    private function onboard(User $user): void
    {
        $purchase = TicketPurchase::create([
            'user_id' => $user->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'total' => 10000,
            'currency' => 'UGX',
            'status' => 'paid',
            'paid_at' => now(),
            'payment_method' => 'flutterwave',
        ]);

        $ticket = Ticket::create([
            'ticket_purchase_id' => $purchase->id,
            'event_id' => $this->event->id,
            'ticket_code' => 'N'.strtoupper(substr(md5((string) $user->id.microtime()), 0, 11)),
            'ticket_type' => 'regular',
            'quantity' => 1,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => $ticket->ticket_code])
            ->assertStatus(201);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/availability", [
                'party_type' => 'solo', 'note' => 'Hello.', 'interests' => ['music'],
            ])->assertStatus(200);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/media", [
                'media' => UploadedFile::fake()->image('me.jpg', 600, 800), 'type' => 'image',
            ])->assertStatus(201);
    }

    private function latest(User $user, string $kind): Notification
    {
        $row = Notification::where('user_id', $user->id)->where('kind', $kind)->latest('id')->first();
        $this->assertNotNull($row, "No {$kind} notification for user {$user->id}.");

        return $row;
    }

    public function test_a_like_notifies_the_other_person_with_the_event_to_open(): void
    {
        $a = $this->user();
        $b = $this->user();
        $this->onboard($a);
        $this->onboard($b);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $b->id, 'action' => 'like',
            ])->assertStatus(200);

        $row = $this->latest($b, 'match_like');
        $this->assertSame($a->id, $row->actor_id);
        $this->assertSame($this->event->id, $row->data['event_id']);

        $this->actingAs($b, 'sanctum')
            ->getJson('/api/v1/notifications')
            ->assertStatus(200)
            ->assertJsonPath('data.notifications.0.kind', 'match_like')
            ->assertJsonPath('data.notifications.0.actor.id', $a->id);

        // A pass is silent.
        $c = $this->user();
        $this->onboard($c);
        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $c->id, 'action' => 'pass',
            ])->assertStatus(200);
        $this->assertSame(0, Notification::where('user_id', $c->id)->where('kind', 'match_like')->count());
    }

    public function test_mutual_like_notifies_the_person_who_liked_first(): void
    {
        $a = $this->user();
        $b = $this->user();
        $this->onboard($a);
        $this->onboard($b);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $b->id, 'action' => 'like',
            ])->assertStatus(200);

        $matchId = $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $a->id, 'action' => 'like',
            ])->assertStatus(201)->json('data.match.id');

        $row = $this->latest($a, 'match_created');
        $this->assertSame($b->id, $row->actor_id);
        $this->assertSame($matchId, $row->data['match_id']);
        $this->assertSame($this->event->id, $row->data['event_id']);
        $this->assertNotNull($row->data['conversation_id']);
        $this->assertSame(EventMatch::class, $row->related_type);

        // The person who completed the match already has the result on screen.
        $this->assertSame(0, Notification::where('user_id', $b->id)->where('kind', 'match_created')->count());
    }

    public function test_a_temporary_message_notifies_without_leaking_the_body(): void
    {
        $a = $this->user();
        $b = $this->user();
        $this->onboard($a);
        $this->onboard($b);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $b->id, 'action' => 'like',
            ]);
        $matchId = $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $a->id, 'action' => 'like',
            ])->json('data.match.id');

        $match = EventMatch::findOrFail($matchId);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/conversations/{$match->conversation_id}/messages", [
                'type' => 'location', 'latitude' => 0.3476, 'longitude' => 32.5825, 'body' => 'secret spot',
            ])->assertStatus(201);

        $row = $this->latest($b, 'match_message');
        $this->assertSame($a->id, $row->actor_id);
        $this->assertSame($matchId, $row->data['match_id']);
        $this->assertSame($match->conversation_id, $row->data['conversation_id']);
        $this->assertStringNotContainsString('secret spot', $row->message);
        $this->assertStringNotContainsString('32.58', $row->message);
        $this->assertArrayNotHasKey('latitude', $row->data);
        $this->assertSame(0, Notification::where('user_id', $a->id)->where('kind', 'match_message')->count());

        // Ordinary threads keep their existing behaviour: no per-message notification.
        $b->update(['dm_privacy_mode' => false]);
        $dmId = $this->actingAs($a, 'sanctum')
            ->postJson('/api/v1/conversations', ['recipient_id' => $b->id])
            ->assertStatus(201)->json('data.conversation.id');

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/conversations/{$dmId}/messages", ['type' => 'text', 'body' => 'Ordinary hello.'])
            ->assertStatus(201);

        $this->assertSame(1, Notification::where('user_id', $b->id)->where('kind', 'match_message')->count());
    }

    public function test_confirmation_request_and_success_both_notify(): void
    {
        $a = $this->user();
        $b = $this->user();
        $this->onboard($a);
        $this->onboard($b);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $b->id, 'action' => 'like',
            ]);
        $matchId = $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $a->id, 'action' => 'like',
            ])->json('data.match.id');

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/matches/{$matchId}/confirm")->assertStatus(200);

        $ask = $this->latest($b, 'match_confirmation_request');
        $this->assertSame($a->id, $ask->actor_id);
        $this->assertSame($matchId, $ask->data['match_id']);
        $this->assertSame(0, Notification::where('user_id', $a->id)->where('kind', 'match_confirmation_request')->count());

        $permanentId = $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/match/matches/{$matchId}/confirm")
            ->assertStatus(200)->json('data.conversation_id');

        foreach ([$a, $b] as $participant) {
            $done = $this->latest($participant, 'match_confirmed');
            $this->assertSame($permanentId, $done->data['conversation_id']);
            $this->assertSame($matchId, $done->data['match_id']);
        }
    }

    public function test_group_invitation_notifies_the_invitee(): void
    {
        $a = $this->user();
        $b = $this->user();
        $this->onboard($a);
        $this->onboard($b);

        $groupId = $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/groups", ['name' => 'Front row'])
            ->assertStatus(201)->json('data.group.id');

        $invitationId = $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/groups/{$groupId}/invitations", ['user_id' => $b->id])
            ->assertStatus(201)->json('data.invitation_id');

        $row = $this->latest($b, 'match_group_invitation');
        $this->assertSame($a->id, $row->actor_id);
        $this->assertSame($invitationId, $row->data['invitation_id']);
        $this->assertSame($groupId, $row->data['group_id']);
        $this->assertStringContainsString('Front row', $row->message);
    }

    public function test_meetup_request_notifies_without_coordinates(): void
    {
        $a = $this->user();
        $b = $this->user();
        $this->onboard($a);
        $this->onboard($b);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $b->id, 'action' => 'like',
            ]);
        $matchId = $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $a->id, 'action' => 'like',
            ])->json('data.match.id');

        foreach ([$a, $b] as $participant) {
            $this->actingAs($participant, 'sanctum')
                ->postJson("/api/v1/match/matches/{$matchId}/confirm")->assertStatus(200);
        }

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/matches/{$matchId}/location/request")->assertStatus(200);

        $row = $this->latest($b, 'match_meetup');
        $this->assertSame($a->id, $row->actor_id);
        $this->assertSame($matchId, $row->data['match_id']);
        $this->assertSame(['match_id', 'event_id'], array_keys($row->data));
        $this->assertSame(0, Notification::where('user_id', $a->id)->where('kind', 'match_meetup')->count());
    }

    public function test_every_matching_kind_is_registered_and_mark_read_still_works(): void
    {
        $kinds = [
            'match_request', 'match_decision', 'match_like', 'match_created',
            'match_confirmation_request', 'match_confirmed', 'match_group_invitation',
            'match_meetup', 'match_message',
        ];

        foreach ($kinds as $kind) {
            $this->assertContains($kind, Notification::KINDS);
        }

        $a = $this->user();
        $b = $this->user();
        $this->onboard($a);
        $this->onboard($b);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $b->id, 'action' => 'like',
            ])->assertStatus(200);

        $this->actingAs($b, 'sanctum')
            ->getJson('/api/v1/notifications/unread-count')->assertStatus(200);

        $this->actingAs($b, 'sanctum')
            ->postJson('/api/v1/notifications/read-all')->assertStatus(200);

        $this->assertSame(0, $b->fresh()->unreadNotificationsCount());
    }
}