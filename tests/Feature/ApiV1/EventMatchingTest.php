<?php

namespace Tests\Feature\ApiV1;

use App\Models\Conversation;
use App\Models\Event;
use App\Models\EventMatch;
use App\Models\MatchAvailability;
use App\Models\MatchingGroup;
use App\Models\MatchingGroupMember;
use App\Models\Message;
use App\Models\Organizer;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Discovery, event-specific media and group matching.
 * Covers spec checks 3-6 and 10.
 */
class EventMatchingTest extends TestCase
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
            'event_name' => 'Lugogo Live',
            'event_date' => now()->toDateString(),
            'start_time' => now()->subHour()->format('H:i:s'),
            'end_time' => now()->addHours(5)->format('H:i:s'),
        ]);
    }

    private function user(array $attributes = []): User
    {
        return User::factory()->create(array_merge(['email_verified_at' => now()], $attributes));
    }

    private function checkIn(User $user): void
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
            'ticket_code' => 'T'.strtoupper(substr(md5((string) $user->id.microtime()), 0, 11)),
            'ticket_type' => 'regular',
            'quantity' => 1,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => $ticket->ticket_code])
            ->assertStatus(201);
    }

    private function onboard(User $user, array $fields = [], bool $capture = true): void
    {
        $this->checkIn($user);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/availability", array_merge([
                'party_type' => 'solo',
                'note' => 'New in town, love live music.',
                'interests' => ['music', 'food'],
            ], $fields))->assertStatus(200);

        if ($capture) {
            $this->actingAs($user, 'sanctum')
                ->postJson("/api/v1/events/{$this->event->id}/match/media", [
                    'media' => UploadedFile::fake()->image('me.jpg', 600, 800),
                    'type' => 'image',
                ])->assertStatus(201);
        }
    }

    public function test_unverified_users_never_appear_in_discovery(): void
    {
        $viewer = $this->user();
        $this->onboard($viewer);

        // Bought a ticket, never scanned.
        $unverified = $this->user();
        TicketPurchase::create([
            'user_id' => $unverified->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'total' => 10000,
            'currency' => 'UGX',
            'status' => 'paid',
            'paid_at' => now(),
        ]);
        MatchAvailability::create([
            'event_id' => $this->event->id,
            'user_id' => $unverified->id,
            'party_type' => 'solo',
            'note' => 'Trying to sneak in',
            'status' => MatchAvailability::STATUS_AVAILABLE,
            'media_path' => 'event-matching/fake.jpg',
            'media_type' => 'image',
            'media_captured_at' => now(),
            'onboarding_completed_at' => now(),
        ]);

        $response = $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/discover")
            ->assertStatus(200);

        $this->assertCount(0, $response->json('data.cards'));
    }

    public function test_media_capture_is_required_before_discovery(): void
    {
        $viewer = $this->user();
        $this->onboard($viewer);

        $noMedia = $this->user();
        $this->onboard($noMedia, [], false);

        $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/discover")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data.cards');

        // The incomplete user cannot browse either.
        $this->actingAs($noMedia, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/discover")
            ->assertStatus(403);
    }

    public function test_cards_show_captured_media_not_the_profile_picture(): void
    {
        $viewer = $this->user();
        $this->onboard($viewer, ['interests' => ['music', 'art']]);

        $candidate = $this->user(['avatar' => 'avatars/ordinary-profile.png']);
        $this->onboard($candidate, ['interests' => ['music', 'tech'], 'note' => 'Hi from the pit.']);

        $card = $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/discover")
            ->assertStatus(200)
            ->json('data.cards.0');

        $this->assertSame('individual', $card['type']);
        $this->assertSame('Hi from the pit.', $card['intro']);
        $this->assertSame('Lugogo Live', $card['event']['event_name']);
        $this->assertSame(['music'], $card['shared_interests']);
        $this->assertNotNull($card['media']['url']);
        $this->assertSame('image', $card['media']['type']);
        $this->assertStringContainsString('/match/media/', $card['media']['url']);
        $this->assertStringContainsString('signature=', $card['media']['url']);

        // The signed URL points at the private capture, and the avatar is untouched.
        $this->assertSame('avatars/ordinary-profile.png', $candidate->fresh()->avatar);
        $availability = MatchAvailability::where('user_id', $candidate->id)->first();
        $this->assertStringStartsWith('event-matching/'.$this->event->id.'/'.$candidate->id.'/', $availability->media_path);
        Storage::disk('local')->assertExists($availability->media_path);
    }

    public function test_matching_media_is_not_public_and_is_denied_to_outsiders(): void
    {
        $candidate = $this->user();
        $this->onboard($candidate);
        $availability = MatchAvailability::where('user_id', $candidate->id)->first();

        $outsider = $this->user();
        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'api.v1.match-media.content',
            now()->addHour(),
            ['availability' => $availability->id, 'viewer' => $outsider->id]
        );

        $this->getJson($url)->assertStatus(403);

        // Tampering with the signature invalidates the grant.
        $this->getJson($url.'&viewer='.$candidate->id)->assertStatus(403);
    }

    public function test_eligible_participant_can_fetch_the_capture(): void
    {
        $candidate = $this->user();
        $this->onboard($candidate);
        $viewer = $this->user();
        $this->onboard($viewer);

        $availability = MatchAvailability::where('user_id', $candidate->id)->first();
        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'api.v1.match-media.content',
            now()->addHour(),
            ['availability' => $availability->id, 'viewer' => $viewer->id]
        );

        $this->get($url)->assertStatus(200);
    }

    public function test_video_capture_enforces_the_short_clip_limit(): void
    {
        $user = $this->user();
        $this->onboard($user, [], false);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/media", [
                'media' => UploadedFile::fake()->create('clip.mp4', 1200, 'video/mp4'),
                'type' => 'video',
                'duration_seconds' => 40,
            ])->assertStatus(422);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/media", [
                'media' => UploadedFile::fake()->create('clip.mp4', 1200, 'video/mp4'),
                'type' => 'video',
                'duration_seconds' => 10,
            ])->assertStatus(201)
            ->assertJsonPath('data.availability.media.type', 'video')
            ->assertJsonPath('data.availability.media.duration_seconds', 10);
    }

    public function test_retake_replaces_the_previous_capture(): void
    {
        $user = $this->user();
        $this->onboard($user);

        $first = MatchAvailability::where('user_id', $user->id)->first()->media_path;

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/media", [
                'media' => UploadedFile::fake()->image('retake.jpg', 600, 800),
                'type' => 'image',
            ])->assertStatus(201);

        $second = MatchAvailability::where('user_id', $user->id)->first()->media_path;

        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);
    }

    public function test_mutual_like_creates_a_match_and_temporary_chat(): void
    {
        $a = $this->user();
        $b = $this->user();
        $this->onboard($a);
        $this->onboard($b);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $b->id, 'action' => 'like',
            ])->assertStatus(200)->assertJsonPath('data.matched', false);

        $response = $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $a->id, 'action' => 'like',
            ])->assertStatus(201)->assertJsonPath('data.matched', true);

        $matchId = $response->json('data.match.id');
        $conversationId = $response->json('data.match.conversation_id');

        $this->assertNotNull($conversationId);
        $this->assertSame(EventMatch::STATUS_ACTIVE, EventMatch::find($matchId)->status);
        $this->assertNotNull(Conversation::find($conversationId)->match_id);
        $this->assertTrue($response->json('data.match.is_temporary'));
    }

    public function test_pass_hides_the_card_and_blocks_never_appear(): void
    {
        $a = $this->user();
        $b = $this->user();
        $c = $this->user();
        $this->onboard($a);
        $this->onboard($b);
        $this->onboard($c);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $b->id, 'action' => 'pass',
            ])->assertStatus(200);

        $a->blockedUsers()->attach($c->id);

        $cards = $this->actingAs($a, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/discover")
            ->assertStatus(200)
            ->json('data.cards');

        $this->assertCount(0, $cards);
    }

    public function test_group_is_not_eligible_until_every_member_finishes_onboarding(): void
    {
        $ownerMember = $this->user();
        $this->onboard($ownerMember);
        $incomplete = $this->user();
        $this->onboard($incomplete, [], false);

        $groupId = $this->actingAs($ownerMember, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/groups", [
                'name' => 'Front row crew', 'max_members' => 6,
            ])->assertStatus(201)->json('data.group.id');

        $this->actingAs($incomplete, 'sanctum')
            ->postJson("/api/v1/match/groups/{$groupId}/join")
            ->assertStatus(422);

        // Force the membership in to prove the eligibility gate still holds.
        MatchingGroupMember::create([
            'matching_group_id' => $groupId,
            'user_id' => $incomplete->id,
            'role' => 'member',
            'status' => MatchingGroupMember::STATUS_ACCEPTED,
            'consented_at' => now(),
            'joined_at' => now(),
        ]);

        $group = MatchingGroup::find($groupId);
        $this->assertFalse($group->isFullyEligible());

        $viewer = $this->user();
        $this->onboard($viewer);

        $cards = $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/discover")
            ->assertStatus(200)
            ->json('data.cards');

        $this->assertCount(0, collect($cards)->where('type', 'group'));

        // Once the second member finishes, the group becomes discoverable.
        $this->actingAs($incomplete, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/media", [
                'media' => UploadedFile::fake()->image('now.jpg', 600, 800),
                'type' => 'image',
            ])->assertStatus(201);

        $this->assertTrue($group->fresh()->isFullyEligible());

        $cards = $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/discover")
            ->assertStatus(200)
            ->json('data.cards');

        $groupCard = collect($cards)->firstWhere('type', 'group');
        $this->assertNotNull($groupCard);
        $this->assertSame('Front row crew', $groupCard['name']);
        $this->assertSame(2, $groupCard['member_count']);
        $this->assertCount(2, $groupCard['members']);
        $this->assertNotNull($groupCard['media']['url']);
    }

    public function test_group_invitation_requires_check_in_and_consent(): void
    {
        $a = $this->user();
        $this->onboard($a);
        $b = $this->user();
        $this->onboard($b);

        $groupId = $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/groups", ['name' => 'Crew'])
            ->assertStatus(201)->json('data.group.id');

        $stranger = $this->user();
        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/groups/{$groupId}/invitations", ['user_id' => $stranger->id])
            ->assertStatus(422);

        $invitationId = $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/groups/{$groupId}/invitations", ['user_id' => $b->id])
            ->assertStatus(201)->json('data.invitation_id');

        // Someone else cannot answer the invitation.
        $this->actingAs($stranger, 'sanctum')
            ->postJson("/api/v1/match/group-invitations/{$invitationId}/respond", ['accept' => true])
            ->assertStatus(403);

        $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/match/group-invitations/{$invitationId}/respond", ['accept' => true])
            ->assertStatus(200)
            ->assertJsonPath('data.group.fully_eligible', true);

        $this->assertNotNull(MatchingGroupMember::where('matching_group_id', $groupId)
            ->where('user_id', $b->id)->first()->consented_at);
    }

    public function test_preferences_persist_and_the_master_switch_gates_matching(): void
    {
        $user = $this->user();
        $this->checkIn($user);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/match/preferences', ['enabled' => false, 'show_groups' => false])
            ->assertStatus(200)
            ->assertJsonPath('data.preferences.enabled', false);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/match/preferences')
            ->assertStatus(200)
            ->assertJsonPath('data.preferences.enabled', false)
            ->assertJsonPath('data.preferences.show_groups', false);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/availability", ['party_type' => 'solo'])
            ->assertStatus(403);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/match/preferences', ['enabled' => true])
            ->assertStatus(200);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/availability", [
                'party_type' => 'solo', 'note' => 'Back in.',
            ])->assertStatus(200);
    }

    public function test_lifecycle_state_tracks_the_journey(): void
    {
        $user = $this->user();

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/me")
            ->assertStatus(200)
            ->assertJsonPath('data.state', 'ticket_purchased');

        $this->checkIn($user);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/me")
            ->assertStatus(200)
            ->assertJsonPath('data.state', 'attendance_verified');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/availability", [
                'party_type' => 'solo', 'note' => 'Hello.',
            ])->assertStatus(200);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/me")
            ->assertStatus(200)
            ->assertJsonPath('data.state', 'matching_onboarding_incomplete');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/media", [
                'media' => UploadedFile::fake()->image('me.jpg', 600, 800), 'type' => 'image',
            ])->assertStatus(201);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/me")
            ->assertStatus(200)
            ->assertJsonPath('data.state', 'available_for_matching');
    }
}