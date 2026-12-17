<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\MatchRequest;
use App\Models\Organizer;
use App\Models\Ticket;
use App\Models\TicketPurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Event Matching after the attendance gate: opting in now requires a verified
 * check-in, and appearing in discovery also requires a captured event photo.
 */
class MatchTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    private User $owner;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->alice = User::factory()->create(['email_verified_at' => now()]);
        $this->bob = User::factory()->create(['email_verified_at' => now()]);

        $this->owner = User::factory()->create(['email_verified_at' => now()]);
        $organizer = Organizer::factory()->create(['user_id' => $this->owner->id]);
        $this->event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'event_name' => 'Match Event',
            'event_date' => now()->toDateString(),
            'start_time' => now()->subHour()->format('H:i:s'),
            'end_time' => now()->addHours(5)->format('H:i:s'),
        ]);
    }

    /** Buy, scan at the door, opt in and capture — the full journey to discoverable. */
    private function onboard(User $user, string $party = 'solo'): void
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
            'ticket_code' => 'CODE'.strtoupper(substr(md5((string) $user->id), 0, 9)),
            'ticket_type' => 'regular',
            'quantity' => 1,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => $ticket->ticket_code])
            ->assertStatus(201);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/availability", [
                'party_type' => $party,
                'note' => 'Here for the music.',
                'interests' => ['music', 'food'],
            ])->assertStatus(200);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/media", [
                'media' => UploadedFile::fake()->image('capture.jpg', 600, 800),
                'type' => 'image',
            ])->assertStatus(201);
    }

    public function test_opt_in_requires_verified_attendance(): void
    {
        $this->actingAs($this->alice, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/availability", ['party_type' => 'solo'])
            ->assertStatus(403);

        $this->assertDatabaseCount('match_availabilities', 0);
    }

    public function test_browse_requires_onboarding(): void
    {
        $this->onboard($this->alice);

        $this->actingAs($this->bob, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/browse")
            ->assertStatus(403);
    }

    public function test_opt_in_browse_and_withdraw(): void
    {
        $this->onboard($this->alice);
        $this->onboard($this->bob, 'group');

        $this->actingAs($this->alice, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/browse")
            ->assertStatus(200)
            ->assertJsonPath('data.people.0.party_type', 'group');

        $this->actingAs($this->alice, 'sanctum')
            ->deleteJson("/api/v1/events/{$this->event->id}/match/availability")
            ->assertStatus(200);

        // Alice withdrew, so she can no longer browse; Bob still sees nobody else.
        $this->actingAs($this->alice, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/browse")
            ->assertStatus(403);
    }

    public function test_send_and_accept_request_opens_a_temporary_match_chat(): void
    {
        $this->onboard($this->alice);
        $this->onboard($this->bob);

        $id = $this->actingAs($this->alice, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/requests", [
                'recipient_id' => $this->bob->id,
                'intro' => 'Hi!',
            ])->assertStatus(201)
            ->json('data.request.id');

        $this->actingAs($this->alice, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/requests", [
                'recipient_id' => $this->bob->id,
            ])->assertStatus(422);

        $this->actingAs($this->bob, 'sanctum')
            ->getJson('/api/v1/match/requests/incoming')
            ->assertStatus(200)
            ->assertJsonPath('data.requests.0.id', $id);

        $conversationId = $this->actingAs($this->bob, 'sanctum')
            ->postJson("/api/v1/match/requests/{$id}/decide", ['decision' => 'accepted'])
            ->assertStatus(200)
            ->json('data.conversation_id');

        $this->assertNotNull($conversationId);
        $this->assertDatabaseHas('conversations', [
            'id' => $conversationId,
            'event_id' => $this->event->id,
        ]);

        // It is a temporary match chat: linked to a match and absent from the normal inbox.
        $this->assertNotNull(\App\Models\Conversation::find($conversationId)->match_id);

        // The temporary thread must not surface in the normal inbox. The event's own
        // group chat legitimately lives there, so assert on the id rather than emptiness.
        $inboxIds = collect($this->actingAs($this->alice, 'sanctum')
            ->getJson('/api/v1/conversations')
            ->assertStatus(200)
            ->json('data.conversations'))->pluck('id')->all();

        $this->assertNotContains($conversationId, $inboxIds);

        $this->actingAs($this->alice, 'sanctum')
            ->getJson('/api/v1/match/conversations')
            ->assertStatus(200)
            ->assertJsonPath('data.conversations.0.conversation.id', $conversationId);
    }

    public function test_sent_requests_are_listed_with_their_real_status(): void
    {
        $this->onboard($this->alice);
        $this->onboard($this->bob);

        $id = $this->actingAs($this->alice, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/requests", [
                'recipient_id' => $this->bob->id,
                'intro' => 'At the front.',
            ])->assertStatus(201)->json('data.request.id');

        $this->actingAs($this->alice, 'sanctum')
            ->getJson('/api/v1/match/requests/outgoing')
            ->assertStatus(200)
            ->assertJsonPath('data.requests.0.id', $id)
            ->assertJsonPath('data.requests.0.status', MatchRequest::STATUS_PENDING)
            ->assertJsonPath('data.requests.0.is_pending', true)
            ->assertJsonPath('data.requests.0.recipient.id', $this->bob->id)
            ->assertJsonPath('data.requests.0.target_type', 'individual');

        // Once decided it stays in the sent list with the new status, and the
        // recipient never sees it in their own sent list.
        $this->actingAs($this->bob, 'sanctum')
            ->postJson("/api/v1/match/requests/{$id}/decide", ['decision' => 'declined'])
            ->assertStatus(200);

        $this->actingAs($this->alice, 'sanctum')
            ->getJson('/api/v1/match/requests/outgoing')
            ->assertStatus(200)
            ->assertJsonPath('data.requests.0.status', MatchRequest::STATUS_DECLINED)
            ->assertJsonPath('data.requests.0.is_pending', false);

        $this->assertSame(0, count(
            $this->actingAs($this->bob, 'sanctum')
                ->getJson('/api/v1/match/requests/outgoing')
                ->assertStatus(200)->json('data.requests')
        ));
    }

    public function test_cannot_decide_others_request(): void
    {
        $this->onboard($this->alice);
        $this->onboard($this->bob);

        $id = $this->actingAs($this->alice, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/requests", [
                'recipient_id' => $this->bob->id,
            ])->json('data.request.id');

        $this->actingAs($this->alice, 'sanctum')
            ->postJson("/api/v1/match/requests/{$id}/decide", ['decision' => 'accepted'])
            ->assertStatus(403);
    }

    public function test_blocked_users_cannot_interact(): void
    {
        $this->onboard($this->alice);
        $this->onboard($this->bob);

        $this->alice->blockedUsers()->attach($this->bob->id);

        $this->actingAs($this->alice, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/requests", [
                'recipient_id' => $this->bob->id,
            ])->assertStatus(403);

        $this->actingAs($this->alice, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/browse")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data.people');
    }

    public function test_cancel_pending_request(): void
    {
        $this->onboard($this->alice);
        $this->onboard($this->bob);

        $id = $this->actingAs($this->alice, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/requests", [
                'recipient_id' => $this->bob->id,
            ])->json('data.request.id');

        $this->actingAs($this->alice, 'sanctum')
            ->postJson("/api/v1/match/requests/{$id}/cancel")
            ->assertStatus(200);

        $this->assertSame(MatchRequest::STATUS_CANCELED, MatchRequest::find($id)->status);
    }

    public function test_send_requires_both_onboarded(): void
    {
        $this->onboard($this->alice);

        $this->actingAs($this->alice, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/requests", [
                'recipient_id' => $this->bob->id,
            ])->assertStatus(403);
    }
}