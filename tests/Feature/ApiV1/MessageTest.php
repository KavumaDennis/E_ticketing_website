<?php

namespace Tests\Feature\ApiV1;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageRead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private User $recipient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['email_verified_at' => now(), 'dm_privacy_mode' => false]);
        $this->recipient = User::factory()->create(['email_verified_at' => now(), 'dm_privacy_mode' => false]);
    }

    public function test_conversations_requires_auth(): void
    {
        $response = $this->getJson('/api/v1/conversations');

        $response->assertStatus(401)
            ->assertJsonPath('success', false);
    }

    public function test_cannot_message_yourself(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/conversations', ['recipient_id' => $this->user->id]);

        $response->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_create_conversation(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/conversations', ['recipient_id' => $this->recipient->id]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['conversation' => ['id', 'participants']]]);

        $this->assertDatabaseHas('conversation_participants', [
            'user_id' => $this->user->id,
        ]);
    }

    public function test_can_send_message_in_conversation(): void
    {
        $conversation = $this->makeConversation();

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'text',
                'body' => 'Hello there!',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.message.body', 'Hello there!');

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'sender_id' => $this->user->id,
        ]);
    }

    public function test_non_participant_cannot_view_messages(): void
    {
        $conversation = $this->makeConversation();
        $outsider = User::factory()->create(['email_verified_at' => now(), 'dm_privacy_mode' => false]);

        $response = $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/v1/conversations/{$conversation->id}/messages");

        $response->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_can_list_messages_as_participant(): void
    {
        $conversation = $this->makeConversation();
        Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $this->user->id,
            'body' => 'First',
            'type' => 'text',
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/conversations/{$conversation->id}/messages");

        $response->assertStatus(200)
            ->assertJsonPath('data.messages.0.body', 'First');
    }

    public function test_blocked_user_cannot_message(): void
    {
        $this->user->blockedUsers()->attach($this->recipient->id);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/conversations', ['recipient_id' => $this->recipient->id]);

        // canMessage returns false when blocked
        $response->assertStatus(403);
    }

    public function test_mark_read_marks_messages(): void
    {
        $conversation = $this->makeConversation();
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $this->recipient->id,
            'body' => 'Read me',
            'type' => 'text',
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/read");

        $response->assertStatus(200)
            ->assertJsonPath('data.marked', 1);

        $this->assertDatabaseHas('message_reads', [
            'message_id' => $message->id,
            'user_id' => $this->user->id,
        ]);
    }

    public function test_non_participant_cannot_mark_read(): void
    {
        $conversation = $this->makeConversation();
        $outsider = User::factory()->create(['email_verified_at' => now(), 'dm_privacy_mode' => false]);

        $response = $this->actingAs($outsider, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/read");

        $response->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    private function makeConversation(): Conversation
    {
        $conversation = Conversation::create(['is_group' => false, 'name' => null, 'event_id' => null]);
        $conversation->participants()->createMany([
            ['user_id' => $this->user->id, 'role' => 'member'],
            ['user_id' => $this->recipient->id, 'role' => 'member'],
        ]);

        return $conversation;
    }
}