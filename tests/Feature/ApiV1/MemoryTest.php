<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\Memory;
use App\Models\Organizer;
use App\Models\Postcard;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Models\UserFollow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MemoryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->user = User::factory()->create(['email_verified_at' => now()]);
    }

    public function test_create_memory_requires_auth(): void
    {
        $this->postJson('/api/v1/memories', ['intent' => 'freeform', 'title' => 'x'])
            ->assertStatus(401);
    }

    public function test_create_freeform_memory_with_media_using_bearer_token(): void
    {
        $token = $this->user->createToken('test')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->post('/api/v1/memories', [
            'intent' => 'freeform',
            'title' => 'Sunday in Kampala',
            'note' => 'Coffee, friends, rain.',
            'privacy' => 'private',
            'memory_date' => now()->toDateString(),
            'media' => [UploadedFile::fake()->image('memory.jpg', 400, 400)],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.memory.intent', 'freeform')
            ->assertJsonPath('data.memory.title', 'Sunday in Kampala')
            ->assertJsonPath('data.memory.privacy', 'private')
            ->assertJsonCount(1, 'data.memory.media');

        $this->assertDatabaseHas('memories', [
            'user_id' => $this->user->id,
            'intent' => 'freeform',
            'title' => 'Sunday in Kampala',
        ]);
    }

    public function test_event_recap_memory_requires_paid_attendance(): void
    {
        [$organizer, $event] = $this->event();

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/memories', [
                'intent' => 'event_recap',
                'event_id' => $event->id,
                'note' => 'great night',
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        TicketPurchase::create([
            'user_id' => $this->user->id,
            'event_id' => $event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'total' => 10000,
            'currency' => 'UGX',
            'status' => 'paid',
            'paid_at' => now(),
            'payment_method' => 'flutterwave',
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/memories', [
                'intent' => 'event_recap',
                'event_id' => $event->id,
                'note' => 'Verified recap',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.memory.intent', 'event_recap')
            ->assertJsonPath('data.memory.event_id', $event->id);

        $this->assertSame($organizer->id, $event->organizer_id);
    }

    public function test_postcard_intent_requires_owned_postcards(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/memories', ['intent' => 'postcard'])
            ->assertStatus(422);

        $other = User::factory()->create(['email_verified_at' => now()]);
        $foreign = Postcard::create([
            'user_id' => $other->id,
            'caption' => 'not mine',
            'privacy' => 'private',
            'published_at' => now(),
            'expires_at' => now()->addMinutes(45),
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/memories', [
                'intent' => 'postcard',
                'postcard_ids' => [$foreign->id],
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $own = Postcard::create([
            'user_id' => $this->user->id,
            'caption' => 'mine',
            'privacy' => 'private',
            'published_at' => now(),
            'expires_at' => now()->addMinutes(45),
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/memories', [
                'intent' => 'postcard',
                'postcard_ids' => [$own->id],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.memory.postcards_count', 1);
    }

    public function test_linked_postcard_media_survives_pruning_after_expiry(): void
    {
        Storage::disk('public')->put('postcards/moment.jpg', 'bytes');

        $postcard = Postcard::create([
            'user_id' => $this->user->id,
            'caption' => 'expiring moment',
            'privacy' => 'private',
            'published_at' => now()->subHour(),
            'expires_at' => now()->subMinute(),
        ]);

        $media = $postcard->media()->create([
            'path' => 'postcards/moment.jpg',
            'type' => 'image',
            'order' => 0,
        ]);

        $memoryId = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/memories', [
                'intent' => 'postcard',
                'postcard_ids' => [$postcard->id],
            ])
            ->assertStatus(201)
            ->json('data.memory.id');

        $this->artisan('posts:prune-expired')->assertSuccessful();

        Storage::disk('public')->assertExists('postcards/moment.jpg');
        $this->assertDatabaseHas('postcard_media', ['id' => $media->id]);

        $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/memories/{$memoryId}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.memory.media');
    }

    public function test_owner_can_update_and_others_cannot(): void
    {
        $memory = $this->memory();

        $this->actingAs($this->user, 'sanctum')
            ->putJson("/api/v1/memories/{$memory->id}", ['title' => 'Edited', 'privacy' => 'followers'])
            ->assertStatus(200)
            ->assertJsonPath('data.memory.title', 'Edited')
            ->assertJsonPath('data.memory.privacy', 'followers');

        $other = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($other, 'sanctum')
            ->putJson("/api/v1/memories/{$memory->id}", ['title' => 'Hijacked'])
            ->assertStatus(403);

        $this->actingAs($other, 'sanctum')
            ->deleteJson("/api/v1/memories/{$memory->id}")
            ->assertStatus(403);
    }

    public function test_followers_privacy_controls_visibility(): void
    {
        $memory = $this->memory(['privacy' => 'followers']);

        $follower = User::factory()->create(['email_verified_at' => now()]);
        UserFollow::create(['follower_id' => $follower->id, 'following_id' => $this->user->id]);
        $stranger = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($follower, 'sanctum')
            ->getJson("/api/v1/memories/{$memory->id}")
            ->assertStatus(200);

        $this->actingAs($stranger, 'sanctum')
            ->getJson("/api/v1/memories/{$memory->id}")
            ->assertStatus(403);
    }

    public function test_link_and_unlink_postcards(): void
    {
        $postcard = Postcard::create([
            'user_id' => $this->user->id,
            'caption' => 'link me',
            'privacy' => 'private',
            'published_at' => now(),
            'expires_at' => now()->addMinutes(45),
        ]);
        $postcard->media()->create(['path' => 'postcards/link.jpg', 'type' => 'image', 'order' => 0]);
        Storage::disk('public')->put('postcards/link.jpg', 'bytes');

        $memory = $this->memory();

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/memories/{$memory->id}/postcards", [
                'postcard_ids' => [$postcard->id],
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.memory.postcards_count', 1)
            ->assertJsonCount(1, 'data.memory.media');

        $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/memories/{$memory->id}/postcards/{$postcard->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.memory.postcards_count', 0)
            ->assertJsonCount(0, 'data.memory.media');

        Storage::disk('public')->assertExists('postcards/link.jpg');
    }

    public function test_delete_memory_removes_own_media_but_keeps_postcard_files(): void
    {
        $postcard = Postcard::create([
            'user_id' => $this->user->id,
            'caption' => 'shared',
            'privacy' => 'private',
            'published_at' => now(),
            'expires_at' => now()->addMinutes(45),
        ]);
        $postcard->media()->create(['path' => 'postcards/shared.jpg', 'type' => 'image', 'order' => 0]);
        Storage::disk('public')->put('postcards/shared.jpg', 'bytes');

        $memoryId = $this->actingAs($this->user, 'sanctum')
            ->post('/api/v1/memories', [
                'intent' => 'postcard',
                'postcard_ids' => [$postcard->id],
                'media' => [UploadedFile::fake()->image('own.jpg', 300, 300)],
            ])
            ->assertStatus(201)
            ->json('data.memory.id');

        $ownPath = Memory::findOrFail($memoryId)->media()->whereNull('postcard_media_id')->value('path');
        $this->assertNotNull($ownPath);
        Storage::disk('public')->assertExists($ownPath);

        $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/memories/{$memoryId}")
            ->assertStatus(204);

        Storage::disk('public')->assertMissing($ownPath);
        Storage::disk('public')->assertExists('postcards/shared.jpg');
    }

    public function test_profile_memories_respect_privacy(): void
    {
        $this->memory(['title' => 'public memory', 'privacy' => 'public']);
        $this->memory(['title' => 'private memory', 'privacy' => 'private']);

        $viewer = User::factory()->create(['email_verified_at' => now()]);

        $titles = collect(
            $this->actingAs($viewer, 'sanctum')
                ->getJson("/api/v1/users/{$this->user->id}/memories")
                ->assertStatus(200)
                ->json('data.memories')
        )->pluck('title')->all();

        $this->assertContains('public memory', $titles);
        $this->assertNotContains('private memory', $titles);
    }

    public function test_the_friends_scope_honours_memory_privacy(): void
    {
        $author = User::factory()->create(['email_verified_at' => now()]);
        UserFollow::create(['follower_id' => $this->user->id, 'following_id' => $author->id]);

        $this->memory(['user_id' => $author->id, 'title' => 'Public recap', 'privacy' => 'public']);
        $this->memory(['user_id' => $author->id, 'title' => 'Followers recap', 'privacy' => 'followers']);
        $this->memory(['user_id' => $author->id, 'title' => 'Private recap', 'privacy' => 'private']);
        $this->memory(['title' => 'My own memory', 'privacy' => 'private']);

        $titles = collect($this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/memories?scope=friends')
            ->assertStatus(200)
            ->json('data.memories'))->pluck('title')->all();

        $this->assertContains('Public recap', $titles);
        $this->assertContains('Followers recap', $titles);
        $this->assertNotContains('Private recap', $titles);
        $this->assertNotContains('My own memory', $titles);

        // Someone who follows nobody only ever sees public work.
        $stranger = User::factory()->create(['email_verified_at' => now()]);

        $this->assertSame(
            ['Public recap'],
            collect($this->actingAs($stranger, 'sanctum')
                ->getJson('/api/v1/memories?scope=friends')
                ->assertStatus(200)
                ->json('data.memories'))->pluck('title')->all()
        );
    }

    public function test_the_default_memory_scope_returns_only_the_viewers_own(): void
    {
        $author = User::factory()->create(['email_verified_at' => now()]);
        $this->memory(['user_id' => $author->id, 'title' => 'Not mine', 'privacy' => 'public']);
        $this->memory(['title' => 'Mine', 'privacy' => 'public']);

        $titles = collect($this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/memories')
            ->assertStatus(200)
            ->json('data.memories'))->pluck('title')->all();

        $this->assertSame(['Mine'], $titles);
    }

    public function test_intent_is_enum_validated(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/memories', ['intent' => 'something_else', 'title' => 'x'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['intent']);
    }

    private function memory(array $attributes = []): Memory
    {
        return Memory::create(array_merge([
            'user_id' => $this->user->id,
            'intent' => 'freeform',
            'title' => 'A memory',
            'privacy' => 'private',
        ], $attributes));
    }

    /**
     * @return array{0: Organizer, 1: Event}
     */
    private function event(): array
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $organizer = Organizer::factory()->create(['user_id' => $owner->id]);
        $event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'event_date' => now()->subDay()->toDateString(),
        ]);

        return [$organizer, $event];
    }
}
