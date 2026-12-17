<?php

namespace Tests\Feature\ApiV1;

use App\Models\Trend;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TrendTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->user = User::factory()->create(['email_verified_at' => now()]);
    }

    public function test_trends_table_uses_caption_without_title_or_body(): void
    {
        $this->assertTrue(Schema::hasColumn('trends', 'caption'));
        $this->assertFalse(Schema::hasColumn('trends', 'title'));
        $this->assertFalse(Schema::hasColumn('trends', 'body'));
    }

    public function test_create_trend_with_caption_and_media_using_bearer_token(): void
    {
        $token = $this->user->createToken('test')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->post('/api/v1/trends', [
            'caption' => 'Kampala nights are unmatched.',
            'media' => [
                UploadedFile::fake()->image('one.jpg', 320, 240),
                UploadedFile::fake()->image('two.png', 300, 300),
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.trend.caption', 'Kampala nights are unmatched.')
            ->assertJsonCount(2, 'data.trend.media');

        $this->assertArrayNotHasKey('title', $response->json('data.trend'));
        $this->assertArrayNotHasKey('body', $response->json('data.trend'));

        $trend = Trend::firstOrFail();
        $this->assertSame($this->user->id, (int) $trend->user_id);
        $this->assertSame('Kampala nights are unmatched.', $trend->caption);
        $this->assertNotNull($trend->image);
        $this->assertDatabaseCount('trend_media', 2);
        Storage::disk('public')->assertExists($trend->image);
    }

    public function test_create_trend_requires_caption(): void
    {
        $token = $this->user->createToken('test')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->postJson('/api/v1/trends', ['title' => 'legacy title']);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors('caption');
    }

    public function test_owner_can_update_trend_caption(): void
    {
        $trend = Trend::factory()->create([
            'user_id' => $this->user->id,
            'caption' => 'Original caption',
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->putJson("/api/v1/trends/{$trend->id}", ['caption' => 'Edited caption'])
            ->assertOk()
            ->assertJsonPath('data.trend.caption', 'Edited caption');

        $this->assertSame('Edited caption', $trend->fresh()->caption);
    }

    public function test_non_owner_cannot_update_trend(): void
    {
        $trend = Trend::factory()->create(['caption' => 'Mine']);

        $other = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($other, 'sanctum')
            ->putJson("/api/v1/trends/{$trend->id}", ['caption' => 'Hijacked'])
            ->assertStatus(403);

        $this->assertSame('Mine', $trend->fresh()->caption);
    }

    public function test_user_can_save_and_unsave_trend(): void
    {
        $trend = Trend::factory()->create(['user_id' => $this->user->id]);

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/trends/{$trend->id}/save")
            ->assertOk()
            ->assertJsonPath('data.is_saved', true)
            ->assertJsonPath('data.saves_count', 1);

        $this->assertDatabaseHas('trend_saves', [
            'trend_id' => $trend->id,
            'user_id' => $this->user->id,
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/trends/{$trend->id}/save")
            ->assertOk()
            ->assertJsonPath('data.is_saved', false)
            ->assertJsonPath('data.saves_count', 0);

        $this->assertDatabaseCount('trend_saves', 0);
    }

    public function test_trend_resource_exposes_saves_count_and_viewer_saved_state(): void
    {
        $trend = Trend::factory()->create(['user_id' => $this->user->id]);
        $other = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($other, 'sanctum')->postJson("/api/v1/trends/{$trend->id}/save")->assertOk();

        $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/trends/{$trend->id}")
            ->assertOk()
            ->assertJsonPath('data.trend.saves_count', 1)
            ->assertJsonPath('data.trend.is_saved', false);
    }

    public function test_public_feed_returns_caption(): void
    {
        Trend::factory()->create(['user_id' => $this->user->id, 'caption' => 'Feed caption']);

        $response = $this->getJson('/api/v1/trends')
            ->assertOk()
            ->assertJsonPath('data.trends.0.caption', 'Feed caption');

        $this->assertArrayNotHasKey('title', $response->json('data.trends.0'));
        $this->assertArrayNotHasKey('body', $response->json('data.trends.0'));
    }
}
