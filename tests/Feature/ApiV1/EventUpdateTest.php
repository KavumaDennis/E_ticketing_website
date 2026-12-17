<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Guards the event update path: events.event_name / location / start_time are
 * NOT NULL in the database, and organizer_id is nullable, so a loose rule or an
 * unguarded ->organizer access used to surface as a 500 instead of a 422/403.
 */
class EventUpdateTest extends TestCase
{
    use RefreshDatabase;

    private User $organizerUser;

    private Organizer $organizer;

    private Event $event;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizerUser = User::factory()->create(['email_verified_at' => now()]);
        $this->organizer = Organizer::factory()->create(['user_id' => $this->organizerUser->id]);
        $this->event = Event::factory()->create([
            'organizer_id' => $this->organizer->id,
            'location' => 'Kampala',
            'venue' => 'Kasubi',
            'start_time' => '19:30:00',
            'end_time' => '23:00:00',
        ]);
        $this->token = $this->organizerUser->createToken('test')->plainTextToken;
    }

    private function putEvent(array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json'])
            ->putJson("/api/v1/events/{$this->event->id}", $payload);
    }

    public function test_empty_value_for_a_not_null_column_is_a_validation_error_not_a_500(): void
    {
        $this->putEvent(['location' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('location');

        $this->assertSame('Kampala', $this->event->fresh()->location);
    }

    public function test_start_time_may_not_be_blanked_because_the_column_is_not_null(): void
    {
        $this->putEvent(['start_time' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('start_time');
    }

    public function test_partial_update_without_event_name_succeeds(): void
    {
        $this->putEvent(['description' => 'Doors open later tonight.'])
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertSame('Doors open later tonight.', $this->event->fresh()->description);
    }

    public function test_end_time_is_still_compared_against_the_stored_start_time(): void
    {
        $this->putEvent(['end_time' => '19:00'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('end_time');

        $this->assertSame('23:00:00', $this->event->fresh()->end_time);
    }

    public function test_times_are_normalised_to_h_is_s_on_update(): void
    {
        $this->putEvent(['start_time' => '20:15', 'end_time' => '21:45'])
            ->assertStatus(200);

        $fresh = $this->event->fresh();
        $this->assertSame('20:15:00', substr((string) $fresh->start_time, 0, 8));
        $this->assertSame('21:45:00', substr((string) $fresh->end_time, 0, 8));
    }

    public function test_event_whose_organizer_was_deleted_is_forbidden_rather_than_crashing(): void
    {
        $orphan = Event::factory()->create(['organizer_id' => null, 'start_time' => '19:30:00']);

        $this->withHeaders(['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json'])
            ->putJson("/api/v1/events/{$orphan->id}", ['description' => 'anything'])
            ->assertStatus(403);
    }
}
