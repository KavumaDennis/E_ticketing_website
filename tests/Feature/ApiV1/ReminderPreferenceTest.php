<?php

namespace Tests\Feature\ApiV1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReminderPreferenceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['email_verified_at' => now()]);
    }

    public function test_reminders_require_auth(): void
    {
        $this->getJson('/api/v1/my-day/reminders')->assertStatus(401);
    }

    public function test_defaults_include_scheduling_fields(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/my-day/reminders')
            ->assertStatus(200)
            ->assertJsonPath('data.preferences.count', 3)
            ->assertJsonPath('data.preferences.timezone', 'Africa/Kampala')
            ->assertJsonPath('data.preferences.quiet_hours_enabled', false)
            ->assertJsonPath('data.preferences.permission_status', 'unknown');
    }

    public function test_scheduling_fields_can_be_updated(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->putJson('/api/v1/my-day/reminders', [
                'timezone' => 'Africa/Nairobi',
                'quiet_hours_enabled' => true,
                'quiet_start_hour' => 23,
                'quiet_end_hour' => 6,
                'permission_status' => 'granted',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.preferences.timezone', 'Africa/Nairobi')
            ->assertJsonPath('data.preferences.quiet_hours_enabled', true)
            ->assertJsonPath('data.preferences.quiet_start_hour', 23)
            ->assertJsonPath('data.preferences.quiet_end_hour', 6)
            ->assertJsonPath('data.preferences.permission_status', 'granted');
    }

    public function test_timezone_must_be_valid(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->putJson('/api/v1/my-day/reminders', ['timezone' => 'Mars/Olympus'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['timezone']);
    }

    public function test_quiet_hours_must_differ_when_enabled(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->putJson('/api/v1/my-day/reminders', [
                'quiet_hours_enabled' => true,
                'quiet_start_hour' => 22,
                'quiet_end_hour' => 22,
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_permission_status_is_enum_validated(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->putJson('/api/v1/my-day/reminders', ['permission_status' => 'maybe'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['permission_status']);
    }

    public function test_active_window_end_must_follow_start(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->putJson('/api/v1/my-day/reminders', ['start_hour' => 20, 'end_hour' => 8])
            ->assertStatus(422);
    }
}
