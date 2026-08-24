<?php

namespace Tests\Feature;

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
            'business_name' => 'KLA Events Co'
        ]);
    }

    /**
     * Test public events directory list.
     */
    public function test_events_directory_page_renders_successfully(): void
    {
        $event = Event::factory()->create([
            'event_name' => 'Concert A',
            'organizer_id' => $this->organizer->id
        ]);

        $response = $this->get('/events');

        $response->assertStatus(200);
        $response->assertSee('Concert A');
    }

    /**
     * Test public single event page rendering.
     */
    public function test_single_event_page_renders_successfully(): void
    {
        $event = Event::factory()->create([
            'event_name' => 'Lugogo Jazz Night',
            'organizer_id' => $this->organizer->id,
            'description' => 'A beautiful night of smooth melodies.'
        ]);

        $response = $this->get("/events/{$event->id}");

        $response->assertStatus(200);
        $response->assertSee('Lugogo Jazz Night');
        $response->assertSee('KLA Events Co');
        $response->assertSee('A beautiful night of smooth melodies.');
    }

    /**
     * Test that guests cannot access the event creation page.
     */
    public function test_guests_cannot_access_create_event_page(): void
    {
        $response = $this->get('/events/create');

        $response->assertRedirect('/login');
    }

    /**
     * Test that an authenticated user who is NOT an organizer cannot create an event.
     */
    public function test_non_organizer_user_cannot_create_event(): void
    {
        $normalUser = User::factory()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($normalUser)->post('/events/store', [
            'event_name' => 'Improvised Event',
            'category' => 'Music',
            'location' => 'Kampala',
            'venue' => 'Design Hub',
            'event_date' => '2026-10-15',
            'start_time' => '18:00',
            'end_time' => '22:00',
        ]);

        $response->assertSessionHasErrors('organizer');
    }

    /**
     * Test that a registered organizer can create an event successfully.
     */
    public function test_organizer_can_create_event_successfully(): void
    {
        $response = $this->actingAs($this->organizerUser)->post('/events/store', [
            'event_name' => 'Standard Tech Meetup',
            'category' => 'Technology',
            'location' => 'Kampala',
            'venue' => 'Innovation Village',
            'event_date' => '2026-09-20',
            'start_time' => '14:00',
            'end_time' => '18:00',
            'description' => 'A gathering for tech geeks.',
            'regular_price' => 15000,
            'regular_quantity' => 100,
        ]);

        $response->assertRedirect(route('events.create'));
        $response->assertSessionHas('success', 'Event created successfully!');

        $this->assertDatabaseHas('events', [
            'event_name' => 'Standard Tech Meetup',
            'organizer_id' => $this->organizer->id,
            'category' => 'Technology',
            'regular_price' => 15000
        ]);
    }
}
