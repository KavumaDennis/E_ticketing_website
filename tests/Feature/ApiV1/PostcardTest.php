<?php

namespace Tests\Feature\ApiV1;

use App\Models\Postcard;
use App\Models\User;
use App\Models\UserFollow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PostcardTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->user = User::factory()->create(['email_verified_at' => now()]);
    }

    public function test_create_postcard_with_media_using_bearer_token(): void
    {
        $token = $this->user->createToken('test')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->post('/api/v1/postcards', [
            'caption' => 'Golden hour in Kampala #kampala',
            'privacy' => 'public',
            'media' => [
                UploadedFile::fake()->image('a.jpg', 400, 400),
                UploadedFile::fake()->image('b.png', 400, 400),
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.postcard.caption', 'Golden hour in Kampala #kampala')
            ->assertJsonPath('data.postcard.kind', 'postcard')
            ->assertJsonPath('data.postcard.hashtags.0', 'kampala')
            ->assertJsonCount(2, 'data.postcard.media');

        $this->assertDatabaseCount('postcards', 1);
        $this->assertDatabaseCount('postcard_media', 2);
        $this->assertNotNull($response->json('data.postcard.expires_at'));
    }

    public function test_postcard_requires_caption_or_media(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/postcards', [])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_attendees_privacy_is_rejected(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/postcards', [
                'caption' => 'attendees only',
                'privacy' => 'attendees',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('privacy');
    }

    public function test_recap_requires_linked_event(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/postcards', [
                'caption' => 'recap',
                'is_recap' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_followers_privacy_visible_to_followers_only(): void
    {
        $author = User::factory()->create(['email_verified_at' => now()]);
        $follower = User::factory()->create(['email_verified_at' => now()]);
        $stranger = User::factory()->create(['email_verified_at' => now()]);

        UserFollow::create(['follower_id' => $follower->id, 'following_id' => $author->id]);

        $id = $this->actingAs($author, 'sanctum')
            ->postJson('/api/v1/postcards', [
                'caption' => 'for followers',
                'privacy' => 'followers',
            ])
            ->json('data.postcard.id');

        $this->actingAs($follower, 'sanctum')
            ->getJson("/api/v1/postcards/{$id}")
            ->assertOk()
            ->assertJsonPath('data.postcard.caption', 'for followers');

        $this->actingAs($stranger, 'sanctum')
            ->getJson("/api/v1/postcards/{$id}")
            ->assertStatus(403);
    }

    public function test_owner_can_update_and_others_cannot(): void
    {
        $id = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/postcards', ['caption' => 'original'])
            ->json('data.postcard.id');

        $this->actingAs($this->user, 'sanctum')
            ->putJson("/api/v1/postcards/{$id}", ['caption' => 'edited #newtag'])
            ->assertOk()
            ->assertJsonPath('data.postcard.caption', 'edited #newtag')
            ->assertJsonPath('data.postcard.hashtags.0', 'newtag');

        $other = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($other, 'sanctum')
            ->putJson("/api/v1/postcards/{$id}", ['caption' => 'hijacked'])
            ->assertStatus(403);

        $this->assertSame('edited #newtag', Postcard::find($id)->caption);
    }

    public function test_media_can_be_added_and_removed(): void
    {
        $id = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/postcards', ['caption' => 'with media'])
            ->json('data.postcard.id');

        $added = $this->actingAs($this->user, 'sanctum')
            ->post("/api/v1/postcards/{$id}/media", [
                'media' => [UploadedFile::fake()->image('c.jpg', 300, 300)],
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->json('data.postcard.media');

        $this->assertCount(1, $added);
        $mediaId = $added[0]['id'];

        $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/postcards/{$id}/media/{$mediaId}")
            ->assertOk()
            ->assertJsonCount(0, 'data.postcard.media');

        $this->assertDatabaseCount('postcard_media', 0);
    }

    public function test_delete_removes_postcard_and_media(): void
    {
        $id = $this->actingAs($this->user, 'sanctum')
            ->post("/api/v1/postcards", [
                'caption' => 'delete me',
                'media' => [UploadedFile::fake()->image('d.jpg', 200, 200)],
            ], ['Accept' => 'application/json'])
            ->json('data.postcard.id');

        $path = Postcard::find($id)->media()->first()->path;

        $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/postcards/{$id}")
            ->assertStatus(204);

        $this->assertSoftDeleted('postcards', ['id' => $id]);
        $this->assertDatabaseCount('postcard_media', 0);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_experience_compatibility_endpoint_creates_experience_postcard(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->post('/api/v1/experiences', [
                'caption' => 'story',
                'media' => UploadedFile::fake()->image('story.jpg', 300, 500),
            ], ['Accept' => 'application/json']);

        $response->assertStatus(201)
            ->assertJsonPath('data.experience.caption', 'story')
            ->assertJsonCount(1, 'data.experience.media');

        $postcard = Postcard::firstOrFail();
        $this->assertSame(Postcard::KIND_EXPERIENCE, $postcard->kind);
        $this->assertTrue($postcard->expires_at->greaterThan(now()->addHours(23)));

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/postcards?kind=experience')
            ->assertOk()
            ->assertJsonCount(1, 'data.postcards');
    }

    public function test_expired_postcard_hidden_from_feed(): void
    {
        Postcard::create([
            'user_id' => $this->user->id,
            'kind' => Postcard::KIND_POSTCARD,
            'caption' => 'old',
            'privacy' => 'public',
            'published_at' => now()->subHour(),
            'expires_at' => now()->subMinute(),
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/postcards')
            ->assertOk()
            ->assertJsonCount(0, 'data.postcards');
    }

    public function test_postcard_comments_support_replies_likes_and_delete(): void
    {
        $other = User::factory()->create(['email_verified_at' => now()]);

        $postcardId = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/postcards', ['caption' => 'vibes tonight'])
            ->assertStatus(201)
            ->json('data.postcard.id');

        $rootId = $this->actingAs($other, 'sanctum')
            ->postJson("/api/v1/postcards/{$postcardId}/comments", ['comment' => 'First!'])
            ->assertStatus(201)
            ->assertJsonPath('data.comment.likes_count', 0)
            ->assertJsonPath('data.comment.is_liked', false)
            ->json('data.comment.id');

        // Reply to root comment
        $replyId = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/postcards/{$postcardId}/comments", [
                'comment' => 'Welcome!',
                'parent_id' => $rootId,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.comment.parent_id', $rootId)
            ->json('data.comment.id');

        // Replying to a nested reply flattens under the root comment instead of failing
        $this->actingAs($other, 'sanctum')
            ->postJson("/api/v1/postcards/{$postcardId}/comments", [
                'comment' => 'Thanks!',
                'parent_id' => $replyId,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.comment.parent_id', $rootId);

        // Toggle comment like on and off
        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/postcard-comments/{$rootId}/like")
            ->assertOk()
            ->assertJsonPath('data.is_liked', true)
            ->assertJsonPath('data.likes_count', 1);

        $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/postcards/{$postcardId}/comments")
            ->assertOk()
            ->assertJsonPath('data.comments.0.likes_count', 1)
            ->assertJsonPath('data.comments.0.is_liked', true)
            ->assertJsonCount(2, 'data.comments.0.replies');

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/postcard-comments/{$rootId}/like")
            ->assertOk()
            ->assertJsonPath('data.is_liked', false)
            ->assertJsonPath('data.likes_count', 0);

        // Author can delete own reply
        $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/postcard-comments/{$replyId}")
            ->assertStatus(204);
    }
}
