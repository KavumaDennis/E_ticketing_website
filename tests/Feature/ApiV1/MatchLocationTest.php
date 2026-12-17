<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\EventMatch;
use App\Models\MatchLocationShare;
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
 * Meetup tracker: consent is independent of matching, coordinates only travel with
 * everyone's permission, and the beam is derived from real stored fixes.
 * Covers spec checks 11-13 and the location half of 14.
 */
class MatchLocationTest extends TestCase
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
            'event_name' => 'Meetup Event',
            'event_date' => now()->toDateString(),
            'start_time' => now()->subHour()->format('H:i:s'),
            'end_time' => now()->addHours(6)->format('H:i:s'),
            'location' => 'Kampala',
            'venue' => 'Lugogo Grounds',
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
            'ticket_code' => 'L'.strtoupper(substr(md5((string) $user->id.microtime()), 0, 11)),
            'ticket_type' => 'regular',
            'quantity' => 1,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => $ticket->ticket_code])
            ->assertStatus(201);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/availability", [
                'party_type' => 'solo', 'note' => 'Find me by the stage.', 'interests' => ['music'],
            ])->assertStatus(200);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/media", [
                'media' => UploadedFile::fake()->image('me.jpg', 600, 800), 'type' => 'image',
            ])->assertStatus(201);
    }

    /** Two onboarded people with a live temporary chat. */
    private function matchedPair(): array
    {
        $a = $this->user();
        $b = $this->user();
        $this->onboard($a);
        $this->onboard($b);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $b->id, 'action' => 'like',
            ])->assertStatus(200);

        $id = $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $a->id, 'action' => 'like',
            ])->assertStatus(201)->json('data.match.id');

        return [$a, $b, EventMatch::findOrFail($id)];
    }

    private function confirm(EventMatch $match, User ...$users): void
    {
        foreach ($users as $user) {
            $this->actingAs($user, 'sanctum')
                ->postJson("/api/v1/match/matches/{$match->id}/confirm")
                ->assertStatus(200);
        }
    }

    private function turnOn(EventMatch $match, User $user): void
    {
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/location/request")
            ->assertStatus(200);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/location/accept")
            ->assertStatus(200);
    }

    private function send(EventMatch $match, User $user, float $lat, float $lng, ?float $heading = null)
    {
        return $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/location", [
                'latitude' => $lat,
                'longitude' => $lng,
                'accuracy' => 8,
                'heading' => $heading,
            ]);
    }

    private function other(array $tracker, User $viewer): array
    {
        foreach ($tracker['participants'] as $participant) {
            if ($participant['user']['id'] !== $viewer->id) {
                return $participant;
            }
        }

        $this->fail('The other participant is missing from the tracker.');
    }

    public function test_matching_and_confirming_never_activate_location_sharing(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $this->confirm($match, $a, $b);

        $this->assertSame(EventMatch::STATUS_CONFIRMED, $match->fresh()->status);
        $this->assertSame(0, MatchLocationShare::where('event_match_id', $match->id)->count());

        $tracker = $this->actingAs($a, 'sanctum')
            ->getJson("/api/v1/match/matches/{$match->id}/location")
            ->assertStatus(200)->json('data.tracker');

        $this->assertFalse($tracker['sharing_active']);
        $this->assertSame('not_started', $tracker['my_status']);
        $this->assertNull($this->other($tracker, $a)['latitude']);
        $this->assertNull($this->other($tracker, $a)['bearing_degrees']);
    }

    public function test_sharing_requires_a_confirmed_match(): void
    {
        [$a, $b, $match] = $this->matchedPair();

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/location/request")
            ->assertStatus(403);

        $this->send($match, $a, 0.3476, 32.5825)->assertStatus(403);
        $this->assertSame(0, MatchLocationShare::where('event_match_id', $match->id)->count());
    }

    public function test_requesting_consent_does_not_reveal_the_other_person(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $this->confirm($match, $a, $b);
        $this->turnOn($match, $a);
        $this->send($match, $a, 0.3476, 32.5825)->assertStatus(200);

        // B has agreed to nothing yet, so A's fix must not be visible to them.
        $tracker = $this->actingAs($b, 'sanctum')
            ->getJson("/api/v1/match/matches/{$match->id}/location")
            ->assertStatus(200)->json('data.tracker');

        $this->assertFalse($tracker['sharing_active']);
        $this->assertSame('not_started', $tracker['my_status']);
        $entry = $this->other($tracker, $b);
        $this->assertSame('active', $entry['status']);
        $this->assertNull($entry['latitude']);
        $this->assertNull($entry['longitude']);
        $this->assertNull($entry['shared_at']);

        // A still sees their own position, which is not a leak.
        $mine = $this->actingAs($a, 'sanctum')
            ->getJson("/api/v1/match/matches/{$match->id}/location")
            ->json('data.tracker.participants');
        $self = collect($mine)->firstWhere('is_self', true);
        $this->assertEqualsWithDelta(0.3476, $self['latitude'], 0.0001);
    }

    public function test_positions_are_refused_until_the_sender_is_actively_sharing(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $this->confirm($match, $a, $b);

        $this->send($match, $a, 0.3476, 32.5825)->assertStatus(403);

        // A request alone is a question, not permission to publish a position.
        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/location/request")
            ->assertStatus(200);
        $this->send($match, $a, 0.3476, 32.5825)->assertStatus(403);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/location/accept")
            ->assertStatus(200);
        $this->send($match, $a, 0.3476, 32.5825)->assertStatus(200);

        $share = MatchLocationShare::where('event_match_id', $match->id)->where('user_id', $a->id)->first();
        $this->assertSame(MatchLocationShare::STATUS_ACTIVE, $share->status);
        $this->assertNotNull($share->consented_at);
        $this->assertEqualsWithDelta(0.3476, $share->latitude, 0.0001);
    }

    public function test_beam_and_distance_come_from_both_real_fixes_and_update(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $this->confirm($match, $a, $b);
        $this->turnOn($match, $a);
        $this->turnOn($match, $b);

        // Kampala, then a point due north of it.
        $this->send($match, $a, 0.3476, 32.5825, 12)->assertStatus(200);
        $this->send($match, $b, 0.3576, 32.5825)->assertStatus(200);

        $tracker = $this->actingAs($a, 'sanctum')
            ->getJson("/api/v1/match/matches/{$match->id}/location")
            ->assertStatus(200)->json('data.tracker');

        $this->assertTrue($tracker['sharing_active']);
        $other = $this->other($tracker, $a);
        $this->assertEqualsWithDelta(0.3576, $other['latitude'], 0.0001);
        // 0.01 degrees of latitude is about 1.11 km, and due north is a 0 degree bearing.
        $this->assertEqualsWithDelta(1112, $other['distance_metres'], 5);
        $this->assertEqualsWithDelta(0, $other['bearing_degrees'], 0.5);
        $this->assertNotNull($other['shared_at']);
        $this->assertSame('Lugogo Grounds', $tracker['venue']['venue']);

        // B walks east: the beam must swing round and the distance must change.
        $this->send($match, $b, 0.3476, 32.5925)->assertStatus(200);

        $moved = $this->other(
            $this->actingAs($a, 'sanctum')
                ->getJson("/api/v1/match/matches/{$match->id}/location")
                ->json('data.tracker'),
            $a
        );

        $this->assertEqualsWithDelta(90, $moved['bearing_degrees'], 1.0);
        $this->assertEqualsWithDelta(1113, $moved['distance_metres'], 5);
        $this->assertNotSame($other['bearing_degrees'], $moved['bearing_degrees']);
    }

    public function test_pausing_hides_every_position_and_blocks_further_updates(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $this->confirm($match, $a, $b);
        $this->turnOn($match, $a);
        $this->turnOn($match, $b);
        $this->send($match, $a, 0.3476, 32.5825)->assertStatus(200);
        $this->send($match, $b, 0.3576, 32.5825)->assertStatus(200);

        $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/location/pause")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'paused');

        $paused = MatchLocationShare::where('event_match_id', $match->id)->where('user_id', $b->id)->first();
        $this->assertNull($paused->latitude);
        $this->assertNull($paused->longitude);
        $this->assertNull($paused->shared_at);

        $tracker = $this->actingAs($a, 'sanctum')
            ->getJson("/api/v1/match/matches/{$match->id}/location")
            ->json('data.tracker');

        $this->assertFalse($tracker['sharing_active']);
        $this->assertNull($this->other($tracker, $a)['latitude']);
        $this->assertNull($this->other($tracker, $a)['distance_metres']);
        // A's own consent is still on, but nobody else's coordinates are released.
        $this->assertSame('active', $tracker['my_status']);

        $this->send($match, $b, 0.36, 32.58)->assertStatus(403);

        // Resuming is an explicit action again.
        $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/location/accept")
            ->assertStatus(200);
        $this->send($match, $b, 0.3576, 32.5825)->assertStatus(200);

        $this->assertTrue(
            $this->actingAs($a, 'sanctum')
                ->getJson("/api/v1/match/matches/{$match->id}/location")
                ->json('data.tracker.sharing_active')
        );
    }

    public function test_stopping_clears_consent_and_the_stored_position(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $this->confirm($match, $a, $b);
        $this->turnOn($match, $a);
        $this->turnOn($match, $b);
        $this->send($match, $b, 0.3576, 32.5825)->assertStatus(200);

        $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/location/stop")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'stopped');

        $stopped = MatchLocationShare::where('event_match_id', $match->id)->where('user_id', $b->id)->first();
        $this->assertNull($stopped->consented_at);
        $this->assertNull($stopped->latitude);
        $this->assertNull($stopped->heading_degrees);
        $this->send($match, $b, 0.3576, 32.5825)->assertStatus(403);
    }

    public function test_outsiders_cannot_read_or_write_a_matches_location(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $this->confirm($match, $a, $b);
        $this->turnOn($match, $a);
        $this->turnOn($match, $b);
        $this->send($match, $a, 0.3476, 32.5825)->assertStatus(200);

        $stranger = $this->user();
        $this->onboard($stranger);

        $this->actingAs($stranger, 'sanctum')
            ->getJson("/api/v1/match/matches/{$match->id}/location")->assertStatus(403);
        $this->actingAs($stranger, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/location/accept")->assertStatus(403);
        $this->send($match, $stranger, 0.3476, 32.5825)->assertStatus(403);

        $this->assertSame(2, MatchLocationShare::where('event_match_id', $match->id)->count());
    }

    public function test_coordinates_are_validated_and_never_enter_notifications(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $this->confirm($match, $a, $b);
        $this->turnOn($match, $a);

        $this->send($match, $a, 95, 32.5825)->assertStatus(422);
        $this->send($match, $a, 0.3476, 200)->assertStatus(422);
        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/location", ['latitude' => 0.3476])
            ->assertStatus(422);

        $notifications = Notification::where('user_id', $b->id)->where('kind', 'match_meetup')->get();
        $this->assertGreaterThan(0, $notifications->count());

        foreach ($notifications as $notification) {
            $this->assertSame($a->id, $notification->actor_id);
            $this->assertSame($match->id, $notification->data['match_id']);
            $this->assertArrayNotHasKey('latitude', $notification->data);
            $this->assertArrayNotHasKey('longitude', $notification->data);
            $this->assertStringNotContainsString('32.58', $notification->message);
        }
    }

    public function test_ending_a_confirmed_match_stops_sharing_but_keeps_the_permanent_chat(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $this->confirm($match, $a, $b);
        $permanentId = $match->fresh()->permanent_conversation_id;
        $this->turnOn($match, $a);
        $this->turnOn($match, $b);
        $this->send($match, $a, 0.3476, 32.5825)->assertStatus(200);
        $this->send($match, $b, 0.3576, 32.5825)->assertStatus(200);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/end")
            ->assertStatus(200);

        $this->assertSame(
            2,
            MatchLocationShare::where('event_match_id', $match->id)
                ->where('status', MatchLocationShare::STATUS_STOPPED)
                ->whereNull('latitude')
                ->count()
        );

        $this->send($match, $a, 0.3476, 32.5825)->assertStatus(403);
        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/location/accept")->assertStatus(403);

        $tracker = $this->actingAs($b, 'sanctum')
            ->getJson("/api/v1/match/matches/{$match->id}/location")
            ->assertStatus(200)->json('data.tracker');
        $this->assertFalse($tracker['sharing_active']);
        $this->assertNull($this->other($tracker, $b)['latitude']);

        // The transferred conversation belongs to ordinary messaging and survives.
        $this->assertDatabaseHas('conversations', ['id' => $permanentId, 'match_id' => null]);
    }

    public function test_event_expiry_stops_sharing_on_confirmed_matches(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $this->confirm($match, $a, $b);
        $this->turnOn($match, $a);
        $this->turnOn($match, $b);
        $this->send($match, $a, 0.3476, 32.5825)->assertStatus(200);
        $this->send($match, $b, 0.3576, 32.5825)->assertStatus(200);

        $this->event->update([
            'event_date' => now()->subDays(2)->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '18:00:00',
        ]);

        $this->artisan('matching:expire', ['--event' => $this->event->id])->assertSuccessful();

        $this->assertSame(
            2,
            MatchLocationShare::where('event_match_id', $match->id)
                ->where('status', MatchLocationShare::STATUS_STOPPED)
                ->whereNull('latitude')
                ->whereNull('shared_at')
                ->count()
        );

        $this->send($match, $a, 0.3476, 32.5825)->assertStatus(403);
        $this->assertFalse($this->event->fresh()->matchingIsActive());
    }

    public function test_a_stale_consent_cannot_publish_a_position(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $this->confirm($match, $a, $b);
        $this->turnOn($match, $a);
        $this->turnOn($match, $b);

        MatchLocationShare::where('event_match_id', $match->id)
            ->where('user_id', $a->id)
            ->update(['expires_at' => now()->subMinute()]);

        $this->send($match, $a, 0.3476, 32.5825)->assertStatus(403);
        $this->assertFalse(
            $this->actingAs($b, 'sanctum')
                ->getJson("/api/v1/match/matches/{$match->id}/location")
                ->json('data.tracker.sharing_active')
        );
    }

    public function test_meeting_point_is_shared_with_participants_only(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $this->confirm($match, $a, $b);

        $this->actingAs($a, 'sanctum')
            ->putJson("/api/v1/match/matches/{$match->id}/meeting-point", [
                'name' => 'Main stage left',
                'latitude' => 0.3480,
                'longitude' => 32.5830,
            ])->assertStatus(200);

        $tracker = $this->actingAs($b, 'sanctum')
            ->getJson("/api/v1/match/matches/{$match->id}/location")
            ->assertStatus(200)->json('data.tracker');

        $this->assertSame('Main stage left', $tracker['meeting_point']['name']);
        $this->assertEqualsWithDelta(0.3480, (float) $tracker['meeting_point']['latitude'], 0.0001);

        $stranger = $this->user();
        $this->actingAs($stranger, 'sanctum')
            ->putJson("/api/v1/match/matches/{$match->id}/meeting-point", ['name' => 'Elsewhere'])
            ->assertStatus(403);
    }
}