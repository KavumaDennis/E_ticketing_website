<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomepageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Create standard organizer and user so factories have them
        $user = User::factory()->create();
        Organizer::factory()->create([
            'user_id' => $user->id
        ]);
    }

    /**
     * Test that the homepage loads successfully.
     */
    public function test_homepage_loads_successfully(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
        $response->assertSee('AKAVAAKO');
    }

    /**
     * Test that the homepage displays seeded events.
     */
    public function test_homepage_displays_seeded_events(): void
    {
        $event = Event::factory()->create([
            'event_name' => 'Uganda Tech Summit 2026',
            'category' => 'Technology'
        ]);

        $response = $this->get('/');

        $response->assertStatus(200);
        $response->assertSee('Uganda Tech Summit 2026');
    }

    /**
     * Test that searching on the homepage filters the events.
     */
    public function test_homepage_search_filters_events(): void
    {
        $matchingEvent = Event::factory()->create([
            'event_name' => 'Afrobeat Concert Uganda',
            'category' => 'Music'
        ]);

        $nonMatchingEvent = Event::factory()->create([
            'event_name' => 'Startup Pitch Night',
            'category' => 'Business'
        ]);

        // Search for "Afrobeat"
        $response = $this->get('/?search=Afrobeat');

        $response->assertStatus(200);
        $response->assertSee('Afrobeat Concert Uganda');
        $response->assertDontSee('Startup Pitch Night');
    }

    /**
     * Test that category filtering on the homepage works.
     */
    public function test_homepage_category_filters_events(): void
    {
        $musicEvent = Event::factory()->create([
            'event_name' => 'Reggae Fest Kampala',
            'category' => 'Music'
        ]);

        $sportsEvent = Event::factory()->create([
            'event_name' => 'Kampala Marathon 2026',
            'category' => 'Sports'
        ]);

        // Filter by "Music" category
        $response = $this->get('/?category=Music');

        $response->assertStatus(200);
        $response->assertSee('Reggae Fest Kampala');
        $response->assertDontSee('Kampala Marathon 2026');
    }
}
