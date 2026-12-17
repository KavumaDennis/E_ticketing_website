<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventTest extends TestCase
{
    use RefreshDatabase;

    private User $organizerUser;
    private Organizer $organizer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizerUser = User::factory()->create(['email_verified_at' => now()]);
        $this->organizer = Organizer::factory()->create([
            'user_id' => $this->organizerUser->id,
            'business_name' => 'KLA Events Co',
        ]);
    }

    public function test_list_events_requires_no_auth(): void
    {
        Event::factory()->create([
            'event_name' => 'Concert A',
            'organizer_id' => $this->organizer->id,
            'event_date' => now()->addDays(5)->toDateString(),
        ]);

        $response = $this->getJson('/api/v1/events');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['events'], 'meta' => ['current_page', 'last_page', 'per_page', 'total']]);
    }

    public function test_show_event_details(): void
    {
        $event = Event::factory()->create([
            'event_name' => 'Lugogo Jazz',
            'organizer_id' => $this->organizer->id,
            'description' => 'Jazz night.',
        ]);

        $response = $this->getJson("/api/v1/events/{$event->id}");

        $response->assertStatus(200)
            ->assertJsonPath('data.event.id', $event->id)
            ->assertJsonPath('data.event.event_name', 'Lugogo Jazz');
    }

    public function test_event_categories(): void
    {
        Event::factory()->create(['organizer_id' => $this->organizer->id, 'category' => 'Music']);
        Event::factory()->create(['organizer_id' => $this->organizer->id, 'category' => 'Tech']);

        $response = $this->getJson('/api/v1/event-categories');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.categories', ['Music', 'Tech']);
    }

    public function test_organizer_can_create_event(): void
    {
        $response = $this->actingAs($this->organizerUser, 'sanctum')
            ->postJson('/api/v1/events', [
                'event_name' => 'Tech Meetup',
                'category' => 'Technology',
                'location' => 'Kampala',
                'venue' => 'Innovation Village',
                'event_date' => now()->addDays(30)->toDateString(),
                'start_time' => '14:00',
                'end_time' => '18:00',
                'regular_price' => 15000,
                'regular_quantity' => 100,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.event.event_name', 'Tech Meetup');

        $this->assertDatabaseHas('events', ['event_name' => 'Tech Meetup']);
    }

    public function test_non_organizer_cannot_create_event(): void
    {
        $normalUser = User::factory()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($normalUser, 'sanctum')
            ->postJson('/api/v1/events', [
                'event_name' => 'X',
                'category' => 'Music',
                'location' => 'Kampala',
                'venue' => 'Hub',
                'event_date' => now()->addDays(2)->toDateString(),
                'start_time' => '14:00',
                'end_time' => '18:00',
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false);
    }

public function test_unauthenticated_cannot_create_event(): void
    {
        $response = $this->postJson('/api/v1/events', [
            'event_name' => 'X',
            'category' => 'Music',
            'location' => 'Kampala',
            'venue' => 'Hub',
            'event_date' => now()->addDays(2)->toDateString(),
            'start_time' => '14:00',
            'end_time' => '18:00',
        ]);

        $response->assertStatus(401)
            ->assertJsonPath('success', false);
    }
    public function test_organizer_can_update_own_event(): void
    {
        $event = Event::factory()->create(['organizer_id' => $this->organizer->id]);

        $response = $this->actingAs($this->organizerUser, 'sanctum')
            ->putJson("/api/v1/events/{$event->id}", [
                'event_name' => 'Updated Event',
                'category' => 'Music',
                'location' => 'Entebbe',
                'venue' => 'Beach',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.event.event_name', 'Updated Event');
    }

    public function test_other_user_cannot_update_event(): void
    {
        $event = Event::factory()->create(['organizer_id' => $this->organizer->id]);
        $otherUser = User::factory()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($otherUser, 'sanctum')
            ->putJson("/api/v1/events/{$event->id}", [
                'event_name' => 'Hacked',
                'category' => 'Music',
                'location' => 'Kampala',
                'venue' => 'Hub',
            ]);

        $response->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_owner_can_delete_event(): void
    {
        $event = Event::factory()->create(['organizer_id' => $this->organizer->id]);

        $response = $this->actingAs($this->organizerUser, 'sanctum')
            ->deleteJson("/api/v1/events/{$event->id}");

        $response->assertStatus(204);
        $this->assertDatabaseMissing('events', ['id' => $event->id]);
    }

    public function test_like_event(): void
    {
        $event = Event::factory()->create(['organizer_id' => $this->organizer->id]);
        $user = User::factory()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$event->id}/like");

        $response->assertStatus(200)
            ->assertJsonPath('data.is_liked', true)
            ->assertJsonPath('data.likes_count', 1);
    }

    public function test_save_event(): void
    {
        $event = Event::factory()->create([
            'organizer_id' => $this->organizer->id,
            'event_date' => now()->addDays(5)->toDateString(),
        ]);
        $user = User::factory()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$event->id}/save");

        $response->assertStatus(200)
            ->assertJsonPath('data.is_saved', true)
            ->assertJsonPath('data.saves_count', 1);

        $this->assertDatabaseHas('saved_events', [
            'user_id' => $user->id,
            'event_id' => $event->id,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$event->id}/save")
            ->assertOk()
            ->assertJsonPath('data.is_saved', false)
            ->assertJsonPath('data.saves_count', 0);
    }

    public function test_comment_event(): void
    {
        $event = Event::factory()->create(['organizer_id' => $this->organizer->id]);
        $user = User::factory()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$event->id}/comments", [
                'comment' => 'Great lineup!',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.comment.comment', 'Great lineup!');

        $this->assertDatabaseHas('event_comments', ['event_id' => $event->id, 'user_id' => $user->id]);
    }
}