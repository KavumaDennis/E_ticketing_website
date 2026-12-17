<?php

namespace Tests\Feature\ApiV1;

use App\Models\Postcard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HashtagMemoryReminderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['email_verified_at' => now()]);
    }

    public function test_hashtags_normalized_and_searchable(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/posts', ['caption' => 'Loving #Kampala #KAMPALA nights']);

        $this->assertDatabaseHas('hashtags', ['tag' => 'kampala']);
        $this->assertDatabaseMissing('hashtags', ['tag' => 'KAMPALA']);

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/hashtags?q=kam')
            ->assertStatus(200)
            ->assertJsonPath('data.hashtags.0.tag', 'kampala');
    }

    public function test_hashtag_feed_returns_posts(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/posts', ['caption' => 'Party #kampala']);

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/hashtags/kampala/feed')
            ->assertStatus(200)
            ->assertJsonPath('data.tag', 'kampala')
            ->assertJsonCount(1, 'data.posts');
    }

    public function test_trends_sync_hashtags_and_appear_in_hashtag_index_and_feed(): void
    {
        $trendId = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/trends', [
                'caption' => 'Soundcheck energy #FYP #KampalaVibes',
                'interest_tags' => ['Nightlife'],
            ])
            ->assertStatus(201)
            ->json('data.trend.id');

        $this->assertDatabaseHas('hashtags', ['tag' => 'fyp', 'usages_count' => 1]);
        $this->assertDatabaseHas('hashtags', ['tag' => 'kampalavibes', 'usages_count' => 1]);
        $this->assertDatabaseHas('hashtags', ['tag' => 'nightlife', 'usages_count' => 1]);

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/hashtags')
            ->assertStatus(200)
            ->assertJsonPath('data.hashtags.0.rank', 1);

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/hashtags/fyp/feed')
            ->assertStatus(200)
            ->assertJsonPath('data.tag', 'fyp')
            ->assertJsonPath('data.usages_count', 1)
            ->assertJsonCount(1, 'data.trends')
            ->assertJsonPath('data.trends.0.id', $trendId);
    }

    public function test_memories_returns_recaps_shape(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/users/{$this->user->id}/memories")
            ->assertStatus(200)
            ->assertJsonStructure([
                'data' => ['recaps', 'attended_events'],
            ]);
    }

    public function test_reminder_preferences_validated(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/my-day/reminders')
            ->assertStatus(200)
            ->assertJsonPath('data.preferences.count', 3);

        $this->actingAs($this->user, 'sanctum')
            ->putJson('/api/v1/my-day/reminders', [
                'enabled' => true,
                'count' => 5,
                'start_hour' => 8,
                'end_hour' => 22,
                'sound_enabled' => false,
            ])->assertStatus(200)
            ->assertJsonPath('data.preferences.count', 5);

        $this->actingAs($this->user, 'sanctum')
            ->putJson('/api/v1/my-day/reminders', ['count' => 4])
            ->assertStatus(422);

        $this->actingAs($this->user, 'sanctum')
            ->putJson('/api/v1/my-day/reminders', ['start_hour' => 20, 'end_hour' => 8])
            ->assertStatus(422);
    }

    public function test_private_posts_hidden_from_others_feed(): void
    {
        Postcard::create([
            'user_id' => $this->user->id,
            'caption' => 'secret',
            'privacy' => 'private',
            'published_at' => now(),
            'expires_at' => now()->addMinutes(45),
        ]);

        $other = User::factory()->create(['email_verified_at' => now()]);

        $ids = collect(
            $this->actingAs($other, 'sanctum')
                ->getJson('/api/v1/posts')
                ->json('data.posts')
        )->pluck('caption')->all();

        $this->assertNotContains('secret', $ids);
    }
}
