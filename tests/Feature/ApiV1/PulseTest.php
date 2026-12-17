<?php

namespace Tests\Feature\ApiV1;

use App\Models\Conversation;
use App\Models\Event;
use App\Models\EventPulseSetting;
use App\Models\Organizer;
use App\Models\PulseMoment;
use App\Models\PulseStream;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PulseTest extends TestCase
{
    use RefreshDatabase;

    private User $organizerUser;
    private Organizer $organizer;
    private Event $liveEvent;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'pulse.livekit.ws_url' => 'wss://test.livekit.cloud',
            'pulse.livekit.api_url' => '',
            'pulse.livekit.api_key' => 'API_TEST_KEY',
            'pulse.livekit.api_secret' => 'super-secret-livekit-signing-key-for-tests',
            'pulse.livekit.egress_public_base_url' => 'https://cdn.akavaako.test',
        ]);

        $this->organizerUser = User::factory()->create(['email_verified_at' => now()]);
        $this->organizer = Organizer::factory()->create(['user_id' => $this->organizerUser->id]);

        $this->liveEvent = Event::factory()->create([
            'organizer_id' => $this->organizer->id,
            'event_date' => now()->toDateString(),
            'start_time' => now()->subHour()->format('H:i:s'),
            'end_time' => now()->addHours(4)->format('H:i:s'),
        ]);
    }

    public function test_event_with_no_livestreams_returns_empty_carousel_without_fabricated_data(): void
    {
        $viewer = User::factory()->create();

        $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/v1/events/{$this->liveEvent->id}/pulse")
            ->assertOk()
            ->assertJsonPath('data.pulse.status', 'live')
            ->assertJsonPath('data.pulse.counts.active_streams', 0)
            ->assertJsonPath('data.pulse.counts.total_live_viewers', 0)
            ->assertJsonCount(0, 'data.pulse.active_streams');

        $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams")
            ->assertOk()
            ->assertJsonPath('data.active_count', 0)
            ->assertJsonCount(0, 'data.streams');
    }

    public function test_upcoming_event_blocks_broadcasting_and_moment_uploads(): void
    {
        $upcoming = Event::factory()->create([
            'organizer_id' => $this->organizer->id,
            'event_date' => now()->addDays(5)->toDateString(),
            'start_time' => '19:00:00',
            'end_time' => '23:00:00',
        ]);

        $attendee = User::factory()->create();
        $this->checkInAttendee($upcoming, $attendee);

        $this->actingAs($attendee, 'sanctum')
            ->getJson("/api/v1/events/{$upcoming->id}/pulse")
            ->assertOk()
            ->assertJsonPath('data.pulse.status', 'upcoming')
            ->assertJsonPath('data.pulse.permissions.can_broadcast', false)
            ->assertJsonPath('data.pulse.permissions.can_upload_moment', false);

        $this->actingAs($attendee, 'sanctum')
            ->postJson("/api/v1/events/{$upcoming->id}/pulse/streams", ['title' => 'Early stream'])
            ->assertStatus(403);
    }

    public function test_unauthorized_and_ticket_only_users_cannot_broadcast_when_verified_attendance_required(): void
    {
        $outsider = User::factory()->create();
        $this->actingAs($outsider, 'sanctum')
            ->postJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams", ['title' => 'Unauthorized'])
            ->assertStatus(403);

        // Owning a paid ticket alone must NOT grant broadcasting under verified_attendees policy.
        $ticketOnly = User::factory()->create();
        $this->paidPurchase($this->liveEvent, $ticketOnly);

        $this->actingAs($ticketOnly, 'sanctum')
            ->postJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams", ['title' => 'Not checked in'])
            ->assertStatus(403);
    }

    public function test_multiple_simultaneous_broadcasters_discoverable_and_viewers_can_switch(): void
    {
        $broadcasterA = User::factory()->create();
        $broadcasterB = User::factory()->create();
        $viewer = User::factory()->create();

        $this->checkInAttendee($this->liveEvent, $broadcasterA);
        $this->checkInAttendee($this->liveEvent, $broadcasterB);

        // Broadcaster A starts and goes live
        $resA = $this->actingAs($broadcasterA, 'sanctum')
            ->postJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams", [
                'title' => 'Front row stage view',
                'allow_replay' => false,
            ])
            ->assertStatus(201);

        $streamAId = $resA->json('data.stream.id');
        $ingestTokenA = $resA->json('data.ingest.token');
        $this->assertNotEmpty($ingestTokenA);
        $this->assertStringNotContainsString('super-secret-livekit-signing-key-for-tests', $resA->getContent());

        // Verify publisher JWT has canPublish=true and canSubscribe=false
        $claimsA = $this->decodeJwtPayload($ingestTokenA);
        $this->assertTrue($claimsA['video']['canPublish']);
        $this->assertFalse($claimsA['video']['canSubscribe']);

        // Duplicate concurrent broadcast by broadcaster A is prevented
        $this->actingAs($broadcasterA, 'sanctum')
            ->postJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams", ['title' => 'Duplicate'])
            ->assertStatus(403);

        $this->actingAs($broadcasterA, 'sanctum')
            ->postJson("/api/v1/pulse/streams/{$streamAId}/go-live")
            ->assertOk()
            ->assertJsonPath('data.stream.status', 'active');

        // Broadcaster B joins simultaneously in the same event PULSE
        $resB = $this->actingAs($broadcasterB, 'sanctum')
            ->postJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams", [
                'title' => 'Backstage energy',
                'allow_replay' => true,
            ])
            ->assertStatus(201);
        $streamBId = $resB->json('data.stream.id');

        $this->actingAs($broadcasterB, 'sanctum')
            ->postJson("/api/v1/pulse/streams/{$streamBId}/go-live")
            ->assertOk();

        // Both active streams appear in the same event's carousel
        $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams")
            ->assertOk()
            ->assertJsonPath('data.active_count', 2)
            ->assertJsonCount(2, 'data.streams');

        // Viewer joins stream A -> receives subscribe-only JWT, viewer_count becomes 1
        $joinA = $this->actingAs($viewer, 'sanctum')
            ->postJson("/api/v1/pulse/streams/{$streamAId}/join")
            ->assertOk()
            ->assertJsonPath('data.stream.viewer_count', 1);

        $viewerClaims = $this->decodeJwtPayload($joinA->json('data.playback.token'));
        $this->assertFalse($viewerClaims['video']['canPublish']);
        $this->assertTrue($viewerClaims['video']['canSubscribe']);
        $sessionKeyA = $joinA->json('data.session_key');

        // Viewer switches from stream A to stream B
        $this->actingAs($viewer, 'sanctum')
            ->postJson("/api/v1/pulse/streams/{$streamAId}/leave", ['session_key' => $sessionKeyA])
            ->assertOk()
            ->assertJsonPath('data.stream.viewer_count', 0);

        $this->actingAs($viewer, 'sanctum')
            ->postJson("/api/v1/pulse/streams/{$streamBId}/join")
            ->assertOk()
            ->assertJsonPath('data.stream.viewer_count', 1);

        // Live comment and reaction on stream B
        $this->actingAs($viewer, 'sanctum')
            ->postJson("/api/v1/pulse/streams/{$streamBId}/comments", ['body' => 'Amazing crowd tonight!'])
            ->assertStatus(201)
            ->assertJsonPath('data.comment.body', 'Amazing crowd tonight!');

        $this->actingAs($viewer, 'sanctum')
            ->postJson("/api/v1/pulse/streams/{$streamBId}/reactions", ['emoji' => '🔥'])
            ->assertStatus(201)
            ->assertJsonPath('data.reactions_count', 1);

        // Broadcaster A ends stream -> removed from active carousel
        $this->actingAs($broadcasterA, 'sanctum')
            ->postJson("/api/v1/pulse/streams/{$streamAId}/end")
            ->assertOk()
            ->assertJsonPath('data.stream.status', 'ended');

        $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams")
            ->assertOk()
            ->assertJsonPath('data.active_count', 1)
            ->assertJsonCount(1, 'data.streams');
    }

    public function test_broadcaster_disconnect_heartbeat_timeout_and_event_ending_close_streams(): void
    {
        $broadcaster = User::factory()->create();
        $this->checkInAttendee($this->liveEvent, $broadcaster);

        $created = $this->actingAs($broadcaster, 'sanctum')
            ->postJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams", ['title' => 'Drop test'])
            ->assertStatus(201);
        $streamId = $created->json('data.stream.id');

        $this->actingAs($broadcaster, 'sanctum')
            ->postJson("/api/v1/pulse/streams/{$streamId}/go-live")
            ->assertOk();

        // Simulate stale broadcaster heartbeat (network loss)
        PulseStream::whereKey($streamId)->update([
            'last_heartbeat_at' => now()->subMinutes(5),
        ]);

        $this->actingAs($this->organizerUser, 'sanctum')
            ->getJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams")
            ->assertOk()
            ->assertJsonPath('data.active_count', 0);

        $this->assertDatabaseHas('pulse_streams', [
            'id' => $streamId,
            'status' => PulseStream::STATUS_FAILED,
        ]);

        // Start another stream, then transition the event from live -> ended
        $second = $this->actingAs($broadcaster, 'sanctum')
            ->postJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams", ['title' => 'Finale'])
            ->assertStatus(201);
        $secondId = $second->json('data.stream.id');
        $this->actingAs($broadcaster, 'sanctum')
            ->postJson("/api/v1/pulse/streams/{$secondId}/go-live")
            ->assertOk();

        $this->actingAs($this->organizerUser, 'sanctum')
            ->putJson("/api/v1/events/{$this->liveEvent->id}/pulse/settings", [
                'status_override' => EventPulseSetting::STATUS_ENDED,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'ended');

        $this->assertDatabaseHas('pulse_streams', [
            'id' => $secondId,
            'status' => PulseStream::STATUS_ENDED,
        ]);

        // New broadcasts are blocked after event ends
        $this->actingAs($broadcaster, 'sanctum')
            ->postJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams", ['title' => 'Too late'])
            ->assertStatus(403);
    }

    public function test_livekit_webhook_signature_verification_and_replay_consent(): void
    {
        $broadcaster = User::factory()->create();
        $this->checkInAttendee($this->liveEvent, $broadcaster);

        $res = $this->actingAs($broadcaster, 'sanctum')
            ->postJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams", [
                'title' => 'Recorded set',
                'allow_replay' => true,
            ])
            ->assertStatus(201);

        $streamId = $res->json('data.stream.id');
        $roomName = $res->json('data.stream.room_name');

        $this->actingAs($broadcaster, 'sanctum')
            ->postJson("/api/v1/pulse/streams/{$streamId}/go-live")
            ->assertOk();

        // Unsigned webhook is rejected with 401
        $this->postJson('/api/v1/webhooks/pulse/livekit', [
            'event' => 'room_finished',
            'room' => ['name' => $roomName],
        ])->assertStatus(401);

        // Signed room_finished webhook ends the stream
        $body = json_encode(['event' => 'room_finished', 'room' => ['name' => $roomName]]);
        $authHeader = 'Bearer '.$this->signLiveKitWebhook($body);

        $this->call('POST', '/api/v1/webhooks/pulse/livekit', [], [], [], [
            'HTTP_AUTHORIZATION' => $authHeader,
            'CONTENT_TYPE' => 'application/json',
        ], $body)->assertOk();

        $this->assertDatabaseHas('pulse_streams', [
            'id' => $streamId,
            'status' => PulseStream::STATUS_ENDED,
        ]);

        // Signed egress_ended webhook attaches replay URL because allow_replay=true
        $egressBody = json_encode([
            'event' => 'egress_ended',
            'egressInfo' => [
                'roomName' => $roomName,
                'fileResults' => [
                    ['filename' => "pulse/replays/event_{$this->liveEvent->id}/clip.mp4"],
                ],
            ],
        ]);
        $this->call('POST', '/api/v1/webhooks/pulse/livekit', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->signLiveKitWebhook($egressBody),
            'CONTENT_TYPE' => 'application/json',
        ], $egressBody)->assertOk();

        $this->actingAs($broadcaster, 'sanctum')
            ->getJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams")
            ->assertOk()
            ->assertJsonCount(1, 'data.replays')
            ->assertJsonPath('data.replays.0.replay_url', "https://cdn.akavaako.test/pulse/replays/event_{$this->liveEvent->id}/clip.mp4");
    }

    public function test_event_moments_upload_photo_video_reactions_comments_and_consent_trend_promotion(): void
    {
        Storage::fake('public');

        $attendee = User::factory()->create();
        $outsider = User::factory()->create();
        $this->paidPurchase($this->liveEvent, $attendee);

        // Outsider without ticket cannot upload under default ticket_holders policy
        $this->actingAs($outsider, 'sanctum')
            ->post("/api/v1/events/{$this->liveEvent->id}/pulse/moments", [
                'media' => UploadedFile::fake()->image('crowd.jpg', 800, 1000),
                'caption' => 'Sneaking in',
            ], ['Accept' => 'application/json'])
            ->assertStatus(403);

        // Ticket holder uploads photo (does NOT auto-promote to Trends without consent)
        $photoRes = $this->actingAs($attendee, 'sanctum')
            ->post("/api/v1/events/{$this->liveEvent->id}/pulse/moments", [
                'media' => UploadedFile::fake()->image('stage.jpg', 1080, 1350),
                'caption' => 'Stage lights are incredible!',
                'width' => 1080,
                'height' => 1350,
            ], ['Accept' => 'application/json'])
            ->assertStatus(201)
            ->assertJsonPath('data.moment.media_type', 'image')
            ->assertJsonPath('data.moment.promoted_to_trend_id', null);

        $momentId = $photoRes->json('data.moment.id');

        // Reject unsupported file type
        $this->actingAs($attendee, 'sanctum')
            ->post("/api/v1/events/{$this->liveEvent->id}/pulse/moments", [
                'media' => UploadedFile::fake()->create('malware.txt', 10, 'text/plain'),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        // Reaction + comment + report
        $this->actingAs($outsider, 'sanctum')
            ->postJson("/api/v1/pulse/moments/{$momentId}/react", ['reaction' => 'heart'])
            ->assertOk()
            ->assertJsonPath('data.likes_count', 1);

        $this->actingAs($outsider, 'sanctum')
            ->postJson("/api/v1/pulse/moments/{$momentId}/comments", ['body' => 'Wish I was there!'])
            ->assertStatus(201)
            ->assertJsonPath('data.comment.body', 'Wish I was there!');

        // Explicit creator consent promotes moment to Trends
        $this->actingAs($attendee, 'sanctum')
            ->postJson("/api/v1/pulse/moments/{$momentId}/promote-trend")
            ->assertStatus(201)
            ->assertJsonPath('data.trend.event.id', $this->liveEvent->id);

        // Non-owner cannot promote someone else's moment to Trends
        $this->actingAs($outsider, 'sanctum')
            ->postJson("/api/v1/pulse/moments/{$momentId}/promote-trend")
            ->assertStatus(403);

        // Appears in user's profile moments endpoint
        $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/v1/users/{$attendee->id}/pulse-moments")
            ->assertOk()
            ->assertJsonCount(1, 'data.moments');
    }

    public function test_sharing_livestream_through_akavaako_messaging_and_organizer_moderation(): void
    {
        $broadcaster = User::factory()->create();
        $friend = User::factory()->create();
        $this->checkInAttendee($this->liveEvent, $broadcaster);

        $res = $this->actingAs($broadcaster, 'sanctum')
            ->postJson("/api/v1/events/{$this->liveEvent->id}/pulse/streams", ['title' => 'Main stage live'])
            ->assertStatus(201);
        $streamId = $res->json('data.stream.id');

        $this->actingAs($broadcaster, 'sanctum')
            ->postJson("/api/v1/pulse/streams/{$streamId}/go-live")
            ->assertOk();

        // Create conversation and share livestream directly via existing messaging API
        $conversation = Conversation::create(['is_group' => false, 'name' => null, 'event_id' => null]);
        $conversation->participants()->createMany([
            ['user_id' => $broadcaster->id, 'role' => 'member'],
            ['user_id' => $friend->id, 'role' => 'member'],
        ]);

        $this->actingAs($broadcaster, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'pulse_stream_share',
                'event_id' => $this->liveEvent->id,
                'pulse_stream_id' => $streamId,
                'body' => 'Come watch the main stage live!',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.message.type', 'pulse_stream_share')
            ->assertJsonPath('data.message.pulse_stream.id', $streamId);

        // Report + organizer termination
        $reportRes = $this->actingAs($friend, 'sanctum')
            ->postJson("/api/v1/pulse/streams/{$streamId}/report", [
                'reason' => 'harassment',
                'details' => 'Inappropriate behavior',
            ])
            ->assertStatus(201);

        $reportId = $reportRes->json('data.report_id');

        $this->actingAs($this->organizerUser, 'sanctum')
            ->postJson("/api/v1/pulse/reports/{$reportId}/resolve", [
                'action' => 'remove_content',
                'reason' => 'Violated event safety policy',
            ])
            ->assertOk()
            ->assertJsonPath('data.report.status', 'actioned');

        $this->assertDatabaseHas('pulse_streams', [
            'id' => $streamId,
            'status' => PulseStream::STATUS_ENDED,
            'moderation_status' => PulseStream::MODERATION_TERMINATED,
        ]);
    }

    private function paidPurchase(Event $event, User $buyer): TicketPurchase
    {
        return TicketPurchase::create([
            'user_id' => $buyer->id,
            'event_id' => $event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'total' => 50000,
            'base_total' => 50000,
            'phone' => '0700000000',
            'reference_id' => 'ref-'.uniqid(),
            'status' => 'paid',
            'paid_at' => now(),
        ]);
    }

    private function checkInAttendee(Event $event, User $user): void
    {
        $purchase = $this->paidPurchase($event, $user);
        $ticket = Ticket::create([
            'ticket_purchase_id' => $purchase->id,
            'event_id' => $event->id,
            'ticket_type' => 'regular',
            'ticket_code' => 'TK-'.strtoupper(uniqid()),
            'status' => 'used',
        ]);

        TicketCheckIn::create([
            'ticket_id' => $ticket->id,
            'event_id' => $event->id,
            'user_id' => $user->id,
            'scanned_by_user_id' => $this->organizerUser->id,
            'scanned_by_role' => 'owner',
            'ticket_code' => $ticket->ticket_code,
            'checked_in_at' => now(),
        ]);
    }

    private function decodeJwtPayload(string $jwt): array
    {
        $parts = explode('.', $jwt);
        $payload = $parts[1];
        $remainder = strlen($payload) % 4;
        if ($remainder > 0) {
            $payload .= str_repeat('=', 4 - $remainder);
        }

        return json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
    }

    private function signLiveKitWebhook(string $rawBody): string
    {
        $header = rtrim(strtr(base64_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
        $claims = [
            'iss' => 'API_TEST_KEY',
            'exp' => time() + 300,
            'sha256' => base64_encode(hash('sha256', $rawBody, true)),
        ];
        $payload = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', "{$header}.{$payload}", 'super-secret-livekit-signing-key-for-tests', true)), '+/', '-_'), '=');

        return "{$header}.{$payload}.{$sig}";
    }
}
