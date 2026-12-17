<?php

namespace Tests\Feature\ApiV1;

use App\Models\Organizer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizerProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_requires_authentication(): void
    {
        $this->getJson('/api/v1/organizer')->assertStatus(401);
        $this->postJson('/api/v1/organizer', [])->assertStatus(401);
    }

    public function test_mine_returns_null_before_onboarding(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/organizer')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.organizer', null);
    }

    public function test_user_can_create_and_update_profile_with_bearer_token(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $token = $user->createToken('test')->plainTextToken;
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];

        $this->withHeaders($headers)->post('/api/v1/organizer', [
            'business_name' => 'Kampala Nights',
            'business_email' => 'hello@kampalanights.test',
            'contact_number' => '+256700000000',
        ])->assertStatus(201)
            ->assertJsonPath('data.organizer.business_name', 'Kampala Nights');

        $this->assertDatabaseHas('organizers', [
            'user_id' => $user->id,
            'business_name' => 'Kampala Nights',
        ]);
        $this->assertDatabaseHas('organizer_members', [
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        // Updating keeps the same row and does not trip the unique email rule.
        $this->withHeaders($headers)->post('/api/v1/organizer', [
            'business_name' => 'Kampala Nights Ltd',
            'business_email' => 'hello@kampalanights.test',
        ])->assertOk()
            ->assertJsonPath('data.organizer.business_name', 'Kampala Nights Ltd');

        $this->assertSame(1, Organizer::where('user_id', $user->id)->count());
    }

    public function test_business_email_must_be_unique_across_organizers(): void
    {
        $other = User::factory()->create(['email_verified_at' => now()]);
        Organizer::factory()->create([
            'user_id' => $other->id,
            'business_email' => 'taken@example.test',
        ]);
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/organizer', [
                'business_name' => 'Mine',
                'business_email' => 'taken@example.test',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('business_email');
    }

    public function test_onboarded_user_can_publish_an_event_with_tba_venue(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $token = $user->createToken('test')->plainTextToken;
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];

        $this->withHeaders($headers)->post('/api/v1/organizer', [
            'business_name' => 'Onboarded Org',
            'business_email' => 'org@example.test',
        ])->assertStatus(201);

        $this->withHeaders($headers)->post('/api/v1/events', [
            'event_name' => 'TBA Night',
            'category' => 'Music',
            'location' => 'TBA',
            'venue' => 'TBA',
            'event_date' => now()->addDays(10)->toDateString(),
            'start_time' => '20:00',
            'regular_price' => 10000,
            'regular_quantity' => 50,
        ])->assertStatus(201)
            ->assertJsonPath('data.event.venue', 'TBA')
            ->assertJsonPath('data.event.location', 'TBA');

        $organizerId = Organizer::where('user_id', $user->id)->value('id');
        $this->assertDatabaseHas('events', [
            'event_name' => 'TBA Night',
            'organizer_id' => $organizerId,
        ]);
    }

    public function test_non_organizer_still_cannot_create_events(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/events', [
                'event_name' => 'No Org',
                'category' => 'Music',
                'location' => 'Kampala',
                'venue' => 'Hub',
                'event_date' => now()->addDays(5)->toDateString(),
                'start_time' => '14:00',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('organizer');
    }
}
