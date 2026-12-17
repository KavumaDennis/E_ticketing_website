<?php

namespace Tests\Feature\ApiV1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Guards the profile edit path. bio / profile_pic were absent from User::$fillable,
 * so update() silently discarded them and the endpoint still answered
 * "Profile updated successfully." — a 200 that wrote nothing. The avatar file was
 * also deleted before the write, leaving profile_pic pointing at a missing image.
 */
class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['email_verified_at' => now()]);
        $this->token = $this->user->createToken('test')->plainTextToken;
    }

    private function auth(): static
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->token]);
    }

    public function test_bio_update_is_persisted_not_silently_dropped(): void
    {
        $this->auth()->putJson("/api/v1/users/{$this->user->id}", ['bio' => 'Booker. Bass. Kampala.'])
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertSame('Booker. Bass. Kampala.', $this->user->fresh()->bio);
    }

    public function test_avatar_upload_lands_on_the_record_and_the_replaced_file_is_retired(): void
    {
        Storage::fake('public');
        $this->user->update(['profile_pic' => 'profile_pics/legacy.jpg']);
        Storage::disk('public')->put('profile_pics/legacy.jpg', 'old');

        $this->auth()
            ->post("/api/v1/users/{$this->user->id}", [
                '_method' => 'PUT',
                'profile_pic' => UploadedFile::fake()->image('new.png', 200, 200),
            ])
            ->assertStatus(200);

        $fresh = $this->user->fresh();
        $this->assertNotSame('profile_pics/legacy.jpg', $fresh->profile_pic);
        Storage::disk('public')->assertExists($fresh->profile_pic);
        Storage::disk('public')->assertMissing('profile_pics/legacy.jpg');
    }

    public function test_the_previous_avatar_survives_a_failed_write(): void
    {
        Storage::fake('public');
        $this->user->update(['profile_pic' => 'profile_pics/legacy.jpg']);
        Storage::disk('public')->put('profile_pics/legacy.jpg', 'old');

        // Oversized upload fails validation, so nothing must be deleted.
        $this->auth()
            ->post("/api/v1/users/{$this->user->id}", [
                '_method' => 'PUT',
                'profile_pic' => UploadedFile::fake()->image('huge.png', 4000, 4000)->size(6000),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('profile_pic');

        $this->assertSame('profile_pics/legacy.jpg', $this->user->fresh()->profile_pic);
        Storage::disk('public')->assertExists('profile_pics/legacy.jpg');
    }

    public function test_another_user_may_not_edit_this_profile(): void
    {
        $stranger = User::factory()->create(['email_verified_at' => now()]);
        $originalBio = $this->user->bio;

        $this->withHeaders(['Authorization' => 'Bearer '.$stranger->createToken('test')->plainTextToken])
            ->putJson("/api/v1/users/{$this->user->id}", ['bio' => 'hijacked'])
            ->assertStatus(403);

        $this->assertSame($originalBio, $this->user->fresh()->bio);
    }
}
