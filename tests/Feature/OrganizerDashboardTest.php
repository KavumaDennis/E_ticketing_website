<?php

namespace Tests\Feature;

use App\Models\Organizer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizerDashboardTest extends TestCase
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
            'business_name' => 'Legacy Events'
        ]);
    }

    /**
     * Test that guests are blocked from settings and analytics.
     */
    public function test_guests_blocked_from_organizer_settings(): void
    {
        $response = $this->get('/dashboard/organizer/settings');
        $response->assertRedirect('/login');

        $responseAnalytics = $this->get('/organizer/analytics');
        $responseAnalytics->assertRedirect('/login');
    }

    /**
     * Test that normal authenticated users without an organizer profile are redirected.
     */
    public function test_users_without_organizer_profile_redirected_to_creation(): void
    {
        $normalUser = User::factory()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($normalUser)->get('/dashboard/organizer/settings');
        $response->assertRedirect(route('organizer.create'));

        $responseAnalytics = $this->actingAs($normalUser)->get('/organizer/analytics');
        $responseAnalytics->assertRedirect(route('organizer.create'));
    }

    /**
     * Test that authorized organizers can render settings and analytics.
     */
    public function test_authorized_organizers_can_access_dashboard(): void
    {
        $response = $this->actingAs($this->organizerUser)->get('/dashboard/organizer/settings');
        $response->assertStatus(200);
        $response->assertSee('Organizer Settings');

        $responseProfile = $this->actingAs($this->organizerUser)->get('/dashboard/organizer/profile');
        $responseProfile->assertStatus(200);
        $responseProfile->assertSee('Legacy Events');

        $responseAnalytics = $this->actingAs($this->organizerUser)->get('/organizer/analytics');
        $responseAnalytics->assertStatus(200);
    }

    /**
     * Test that settings can be updated successfully by the organizer.
     */
    public function test_organizers_can_update_settings(): void
    {
        $response = $this->actingAs($this->organizerUser)->post('/dashboard/organizer/settings', [
            'contact_email' => 'contact@legacy.com',
            'contact_number' => '+256770000000',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success', 'Settings updated successfully!');

        $this->assertDatabaseHas('organizers', [
            'id' => $this->organizer->id,
            'contact_email' => 'contact@legacy.com',
        ]);
    }
}
