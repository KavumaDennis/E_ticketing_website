<?php

namespace Tests\Feature\ApiV1;

use App\Models\Postcard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PostTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['email_verified_at' => now()]);
    }

    public function test_feed_requires_auth(): void
    {
        $this->getJson('/api/v1/posts')
            ->assertStatus(401)
            ->assertJsonPath('success', false);
    }

    public function test_create_post_with_valid_data(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/posts', ['caption' => 'Hello #kampala nights']);

        $response->assertStatus(201)
            ->assertJsonPath('data.post.caption', 'Hello #kampala nights')
            ->assertJsonPath('data.post.hashtags.0', 'kampala');

        $this->assertNotNull($response->json('data.post.expires_at'));
        $this->assertDatabaseHas('hashtags', ['tag' => 'kampala']);
    }

    public function test_create_post_rejects_empty_payload(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/posts', [])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_recap_requires_event(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/posts', ['caption' => 'recap', 'is_recap' => true])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_expired_posts_excluded_from_feed(): void
    {
        $live = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/posts', ['caption' => 'live post'])
            ->json('data.post.id');

        $expired = Postcard::create([
            'user_id' => $this->user->id,
            'caption' => 'old post',
            'privacy' => 'public',
            'published_at' => now()->subHour(),
            'expires_at' => now()->subMinute(),
        ]);

        $ids = collect(
            $this->actingAs($this->user, 'sanctum')
                ->getJson('/api/v1/posts')
                ->json('data.posts')
        )->pluck('id')->all();

        $this->assertContains($live, $ids);
        $this->assertNotContains($expired->id, $ids);
    }

    public function test_posts_feed_excludes_experience_postcards(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/posts', ['caption' => 'regular postcard']);

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/postcards', ['caption' => 'moment', 'kind' => 'experience'])
            ->assertStatus(201);

        $ids = collect(
            $this->actingAs($this->user, 'sanctum')
                ->getJson('/api/v1/posts')
                ->json('data.posts')
        )->pluck('caption')->all();

        $this->assertContains('regular postcard', $ids);
        $this->assertNotContains('moment', $ids);
    }

    public function test_duplicate_likes_prevented(): void
    {
        $id = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/posts', ['caption' => 'like me'])
            ->json('data.post.id');

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/posts/{$id}/like")
            ->assertJsonPath('data.status', 'liked');

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/posts/{$id}/like")
            ->assertJsonPath('data.status', 'unliked')
            ->assertJsonPath('data.likes_count', 0);

        $this->assertDatabaseCount('postcard_likes', 0);
    }

    public function test_repost_expires_and_preserves_attribution(): void
    {
        $author = User::factory()->create(['email_verified_at' => now()]);

        $id = $this->actingAs($author, 'sanctum')
            ->postJson('/api/v1/posts', ['caption' => 'original'])
            ->json('data.post.id');

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/posts/{$id}/repost")
            ->assertStatus(201)
            ->assertJsonPath('data.is_reposted', true);

        $this->assertDatabaseHas('postcard_reposts', [
            'postcard_id' => $id,
            'user_id' => $this->user->id,
        ]);

        $post = Postcard::find($id);
        $this->assertSame((int) $author->id, (int) $post->user_id);
    }

    public function test_cannot_delete_others_post(): void
    {
        $id = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/posts', ['caption' => 'mine'])
            ->json('data.post.id');

        $other = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($other, 'sanctum')
            ->deleteJson("/api/v1/posts/{$id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('postcards', ['id' => $id]);
    }

    public function test_comment_requires_view_access(): void
    {
        $private = Postcard::create([
            'user_id' => $this->user->id,
            'caption' => 'private',
            'privacy' => 'private',
            'published_at' => now(),
            'expires_at' => now()->addMinutes(45),
        ]);

        $other = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($other, 'sanctum')
            ->postJson("/api/v1/posts/{$private->id}/comments", ['comment' => 'hi'])
            ->assertStatus(403);
    }
}
