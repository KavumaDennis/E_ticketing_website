<?php

namespace Tests\Feature\ApiV1;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageRead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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

    /**
     * A voice note has to arrive with the label the sender's device gave it, its length and a
     * URL the player can actually fetch — attachments live on the private disk, so the old
     * asset('storage/…') URL was a guaranteed 404 in the mobile app.
     */
    public function test_voice_note_persists_name_duration_and_a_working_url(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $conversation = $this->makeConversation();

        $response = $this->actingAs($this->user, 'sanctum')
            ->post("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'voice',
                'files' => [UploadedFile::fake()->createWithContent('note.webm', 'BODY')],
                'names' => ['note.webm'],
                'durations' => [7],
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.message.attachments.0.name', 'note.webm')
            ->assertJsonPath('data.message.attachments.0.duration', 7)
            ->assertJsonPath('data.message.attachments.0.kind', 'voice');

        $attachment = \App\Models\MessageAttachment::firstOrFail();
        $this->assertDatabaseHas('message_attachments', [
            'id' => $attachment->id,
            'name' => 'note.webm',
            'duration_seconds' => 7,
        ]);

        $url = $response->json('data.message.attachments.0.url');
        $this->assertStringContainsString('signature=', $url);
        $this->get($url)->assertOk()->assertHeader('Content-Type', $attachment->type);
    }

    public function test_an_attachment_url_does_not_survive_a_tampered_viewer_or_signature(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $conversation = $this->makeConversation();
        $outsider = User::factory()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->post("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'image',
                'files' => [UploadedFile::fake()->image('shot.jpg')],
            ]);

        $url = $response->json('data.message.attachments.0.url');
        $this->get($url)->assertOk();

        // Swap in a viewer who is not in the conversation; the signature no longer matches.
        $tampered = preg_replace('/viewer=\d+/', 'viewer='.$outsider->id, $url);
        $this->assertNotSame($url, $tampered);
        $this->get($tampered)->assertStatus(403);
    }

    public function test_range_requests_are_answered_so_video_and_voice_can_seek(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $conversation = $this->makeConversation();

        $response = $this->actingAs($this->user, 'sanctum')
            ->post("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'video',
                'files' => [UploadedFile::fake()->createWithContent('clip.mp4', 'ABCDEFGH')],
            ]);

        $url = $response->json('data.message.attachments.0.url');
        $this->withHeaders(['Range' => 'bytes=0-3'])->get($url)
            ->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-3/8');
    }

    public function test_event_recommendation_carries_a_structured_preview(): void
    {
        $conversation = $this->makeConversation();
        $event = \App\Models\Event::factory()->create([
            'event_name' => 'Bass in the Park',
            'location' => 'Kamila Avenue',
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'event_share',
                'event_id' => $event->id,
                'body' => 'Come with me',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.message.type', 'event_recommendation')
            ->assertJsonPath('data.message.event.id', $event->id)
            ->assertJsonPath('data.message.event.event_name', 'Bass in the Park')
            ->assertJsonPath('data.message.event.location', 'Kamila Avenue');
    }

    public function test_the_share_sheet_flow_opens_a_thread_and_delivers_the_card(): void
    {
        // The sheet only lists mutual follows, so the recipient must be a real friend
        // while their DM privacy stays on the default (friends-only) setting.
        $this->recipient->update(['dm_privacy_mode' => true]);
        foreach ([[$this->user->id, $this->recipient->id], [$this->recipient->id, $this->user->id]] as [$follower, $following]) {
            \Illuminate\Support\Facades\DB::table('user_follows')->insert([
                'follower_id' => $follower,
                'following_id' => $following,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $event = \App\Models\Event::factory()->create([
            'event_name' => 'Lake Turn',
            'venue' => 'Lake Victoria Park',
            'location' => 'Jinja Road',
        ]);

        $created = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/conversations', ['recipient_id' => $this->recipient->id]);
        $created->assertStatus(201);
        $conversationId = $created->json('data.conversation.id');

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversationId}/messages", [
                'type' => 'event_recommendation',
                'event_id' => $event->id,
                'body' => 'Thought you would like Lake Turn',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.message.type', 'event_recommendation');

        // The friend receives the structured card, not a bare link.
        $this->actingAs($this->recipient, 'sanctum')
            ->getJson("/api/v1/conversations/{$conversationId}/messages")
            ->assertStatus(200)
            ->assertJsonPath('data.messages.0.type', 'event_recommendation')
            ->assertJsonPath('data.messages.0.event.event_name', 'Lake Turn')
            ->assertJsonPath('data.messages.0.event.venue', 'Lake Victoria Park');

        // And the inbox row previews it with an unread badge.
        $this->actingAs($this->recipient, 'sanctum')
            ->getJson('/api/v1/conversations')
            ->assertStatus(200)
            ->assertJsonPath('data.conversations.0.last_message.event.event_name', 'Lake Turn')
            ->assertJsonPath('data.conversations.0.unread_messages_count', 1);
    }

    public function test_reply_carries_the_quoted_message_preview(): void
    {
        $conversation = $this->makeConversation();
        $parent = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $this->recipient->id,
            'body' => 'Where are we meeting?',
            'type' => 'text',
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'text',
                'body' => 'By the main gate.',
                'reply_to_id' => $parent->id,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.message.reply_to.id', $parent->id)
            ->assertJsonPath('data.message.reply_to.body', 'Where are we meeting?')
            ->assertJsonPath('data.message.reply_to.sender.id', $this->recipient->id);

        $this->assertDatabaseHas('messages', ['id' => $response->json('data.message.id'), 'reply_to_id' => $parent->id]);
    }

    public function test_location_message_is_returned_as_coordinates_not_json_text(): void
    {
        $conversation = $this->makeConversation();

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'location',
                'body' => 'Collo',
                'latitude' => 0.34705,
                'longitude' => 32.5825,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.message.location.latitude', 0.34705)
            ->assertJsonPath('data.message.location.longitude', 32.5825)
            ->assertJsonPath('data.message.location.label', 'Collo');
    }

    public function test_delivery_status_goes_sent_then_delivered_then_seen(): void
    {
        $conversation = $this->makeConversation();

        $sent = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'body' => 'Ping'])
            ->assertStatus(201)
            ->json('data.message');
        $this->assertSame('sent', $sent['delivery_status']);

        $this->actingAs($this->recipient, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/delivered")
            ->assertStatus(200)
            ->assertJsonPath('data.marked', 1);

        $this->assertDatabaseHas('message_deliveries', [
            'message_id' => $sent['id'],
            'user_id' => $this->recipient->id,
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/conversations/{$conversation->id}/messages")
            ->assertJsonPath('data.messages.0.delivery_status', 'delivered');

        $this->actingAs($this->recipient, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/read")
            ->assertStatus(200);

        $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/conversations/{$conversation->id}/messages")
            ->assertJsonPath('data.messages.0.delivery_status', 'seen');
    }

    public function test_marking_read_also_records_delivery(): void
    {
        $conversation = $this->makeConversation();
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $this->recipient->id,
            'body' => 'Seen without a delivered beacon',
            'type' => 'text',
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/read")->assertStatus(200);

        $this->assertDatabaseHas('message_deliveries', [
            'message_id' => $message->id,
            'user_id' => $this->user->id,
        ]);
    }

    public function test_the_sender_can_delete_their_own_message_and_it_disappears_for_everyone(): void
    {
        $conversation = $this->makeConversation();
        $message = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'body' => 'Oops'])
            ->assertStatus(201)
            ->json('data.message.id');

        $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/messages/{$message}")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        // Soft delete: the row is kept, the history stays auditable, the bubble is gone.
        $this->assertSoftDeleted('messages', ['id' => $message]);
        $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/conversations/{$conversation->id}/messages")
            ->assertJsonCount(0, 'data.messages');
    }

    public function test_a_participant_cannot_delete_someone_elses_message(): void
    {
        $conversation = $this->makeConversation();
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $this->user->id,
            'body' => 'Mine',
            'type' => 'text',
        ]);

        $this->actingAs($this->recipient, 'sanctum')
            ->deleteJson("/api/v1/messages/{$message->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('messages', ['id' => $message->id, 'deleted_at' => null]);
    }

    public function test_reactions_are_grouped_for_everyone_and_tapping_again_removes_them(): void
    {
        $conversation = $this->makeConversation();
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $this->recipient->id,
            'body' => 'See you at the gate',
            'type' => 'text',
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/messages/{$message->id}/react", ['emoji' => '👍'])
            ->assertStatus(200)
            ->assertJsonPath('data.reacted', true);

        $this->actingAs($this->recipient, 'sanctum')
            ->getJson("/api/v1/conversations/{$conversation->id}/messages")
            ->assertStatus(200)
            ->assertJsonPath('data.messages.0.reactions.0.emoji', '👍')
            ->assertJsonPath('data.messages.0.reactions.0.count', 1)
            ->assertJsonPath('data.messages.0.reactions.0.reacted', false);

        // Same emoji again is an un-react, not a second count.
        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/messages/{$message->id}/react", ['emoji' => '👍'])
            ->assertStatus(200)
            ->assertJsonPath('data.reacted', false);

        $this->assertDatabaseMissing('message_reactions', ['message_id' => $message->id]);
    }

    public function test_a_participant_can_report_someone_elses_message(): void
    {
        $conversation = $this->makeConversation();
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $this->user->id,
            'body' => 'Spam again',
            'type' => 'text',
        ]);

        $this->actingAs($this->recipient, 'sanctum')
            ->postJson("/api/v1/messages/{$message->id}/report", ['reason' => 'Spam'])
            ->assertStatus(200);

        $this->assertDatabaseHas('user_reports', [
            'reporter_id' => $this->recipient->id,
            'message_id' => $message->id,
            'reason' => 'Spam',
            'status' => 'open',
        ]);
    }

    public function test_blocking_from_a_conversation_stops_new_chats_with_that_user(): void
    {
        $conversation = $this->makeConversation();

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/block")
            ->assertStatus(200);

        $this->assertDatabaseHas('user_blocks', [
            'blocker_id' => $this->user->id,
            'blocked_id' => $this->recipient->id,
        ]);

        $this->actingAs($this->recipient, 'sanctum')
            ->postJson('/api/v1/conversations', ['recipient_id' => $this->user->id])
            ->assertStatus(403);
    }

    public function test_a_reply_cannot_quote_a_message_from_another_conversation(): void
    {
        $mine = $this->makeConversation();
        $other = Conversation::create(['is_group' => false]);
        $stranger = User::factory()->create(['email_verified_at' => now()]);
        $other->participants()->createMany([
            ['user_id' => $this->recipient->id, 'role' => 'member'],
            ['user_id' => $stranger->id, 'role' => 'member'],
        ]);
        $private = Message::create([
            'conversation_id' => $other->id,
            'sender_id' => $stranger->id,
            'body' => 'Secret',
            'type' => 'text',
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/conversations/{$mine->id}/messages", [
                'type' => 'text',
                'body' => 'Quoting',
                'reply_to_id' => $private->id,
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('messages', ['reply_to_id' => $private->id]);
    }

    public function test_a_blocked_thread_rejects_new_messages_from_both_sides(): void
    {
        $conversation = $this->makeConversation();
        $this->recipient->blockedUsers()->attach($this->user->id);

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'body' => 'Hello?'])
            ->assertStatus(403);

        $this->actingAs($this->recipient, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'body' => 'Bye'])
            ->assertStatus(403);

        $this->assertDatabaseCount('messages', 0);
    }

    public function test_an_empty_text_message_is_rejected(): void
    {
        $conversation = $this->makeConversation();

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'body' => '   '])
            ->assertStatus(422);
    }

    public function test_media_types_only_accept_their_own_file_family(): void
    {
        Storage::fake('local');
        $conversation = $this->makeConversation();

        $this->actingAs($this->user, 'sanctum')
            ->post("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'image',
                'files' => [UploadedFile::fake()->create('invoice.pdf', 20, 'application/pdf')],
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $this->actingAs($this->user, 'sanctum')
            ->post("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'document',
                'files' => [UploadedFile::fake()->create('run.exe', 20, 'application/x-msdownload')],
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $this->actingAs($this->user, 'sanctum')
            ->post("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'image',
                'files' => [UploadedFile::fake()->create('huge.jpg', 16 * 1024, 'image/jpeg')],
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $this->assertDatabaseCount('message_attachments', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_document_keeps_its_name_type_and_size(): void
    {
        Storage::fake('local');
        $conversation = $this->makeConversation();

        $response = $this->actingAs($this->user, 'sanctum')
            ->post("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'document',
                'files' => [UploadedFile::fake()->create('Ticket terms.pdf', 40, 'application/pdf')],
                'names' => ['../../Ticket terms.pdf'],
            ], ['Accept' => 'application/json']);

        $response->assertStatus(201)
            ->assertJsonPath('data.message.type', 'document')
            ->assertJsonPath('data.message.attachments.0.kind', 'document')
            ->assertJsonPath('data.message.attachments.0.name', 'Ticket terms.pdf')
            ->assertJsonPath('data.message.attachments.0.type', 'application/pdf')
            ->assertJsonPath('data.message.attachments.0.size', 40 * 1024);

        $path = \App\Models\MessageAttachment::firstOrFail()->path;
        $this->assertStringStartsWith('private/message_attachments/', $path);
        Storage::disk('local')->assertExists($path);
    }

    public function test_image_dimensions_and_voice_waveform_are_persisted(): void
    {
        Storage::fake('local');
        $conversation = $this->makeConversation();

        $this->actingAs($this->user, 'sanctum')
            ->post("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'image',
                'body' => 'Front row',
                'files' => [UploadedFile::fake()->image('shot.jpg', 40, 30)],
                'widths' => [1200],
                'heights' => [900],
            ], ['Accept' => 'application/json'])
            ->assertStatus(201)
            ->assertJsonPath('data.message.body', 'Front row')
            ->assertJsonPath('data.message.attachments.0.width', 1200)
            ->assertJsonPath('data.message.attachments.0.height', 900);

        $voice = $this->actingAs($this->user, 'sanctum')
            ->post("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'voice',
                'files' => [UploadedFile::fake()->create('note.m4a', 10, 'audio/mp4')],
                'durations' => [4],
                'waveforms' => [json_encode([5, 40, 140, -3, 72.6])],
            ], ['Accept' => 'application/json']);

        // Out-of-range values are clamped server side; the client is not trusted with the shape.
        $voice->assertStatus(201)
            ->assertJsonPath('data.message.attachments.0.waveform', [5, 40, 100, 0, 73]);

        $this->actingAs($this->recipient, 'sanctum')
            ->getJson("/api/v1/conversations/{$conversation->id}/messages")
            ->assertJsonPath('data.messages.1.attachments.0.waveform', [5, 40, 100, 0, 73])
            ->assertJsonPath('data.messages.1.attachments.0.duration', 4);
    }

    public function test_inbox_is_ordered_by_latest_message_not_thread_creation(): void
    {
        $older = $this->makeConversation();
        $third = User::factory()->create(['email_verified_at' => now()]);
        $newer = Conversation::create(['is_group' => false]);
        $newer->participants()->createMany([
            ['user_id' => $this->user->id, 'role' => 'member'],
            ['user_id' => $third->id, 'role' => 'member'],
        ]);

        $this->travel(5)->minutes();
        Message::create(['conversation_id' => $older->id, 'sender_id' => $this->recipient->id, 'body' => 'Bump', 'type' => 'text']);

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/conversations')
            ->assertJsonPath('data.conversations.0.id', $older->id)
            ->assertJsonPath('data.conversations.1.id', $newer->id);
    }

    public function test_api_activity_marks_the_user_online_for_their_contacts(): void
    {
        $conversation = $this->makeConversation();

        $this->actingAs($this->recipient, 'sanctum')->getJson('/api/v1/conversations')->assertOk();

        $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/conversations/{$conversation->id}")
            ->assertJsonPath('data.conversation.participants.0.is_online', true);

        $this->travel(10)->minutes();

        $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/conversations/{$conversation->id}")
            ->assertJsonPath('data.conversation.participants.0.is_online', false);
    }

    public function test_orphaned_attachment_files_are_pruned(): void
    {
        Storage::fake('local');
        $conversation = $this->makeConversation();

        $this->actingAs($this->user, 'sanctum')
            ->post("/api/v1/conversations/{$conversation->id}/messages", [
                'type' => 'image',
                'files' => [UploadedFile::fake()->image('kept.jpg')],
            ], ['Accept' => 'application/json'])
            ->assertStatus(201);
        $kept = \App\Models\MessageAttachment::firstOrFail()->path;

        Storage::disk('local')->put('private/message_attachments/orphan.jpg', 'x');
        touch(Storage::disk('local')->path('private/message_attachments/orphan.jpg'), now()->subDays(2)->getTimestamp());
        touch(Storage::disk('local')->path($kept), now()->subDays(2)->getTimestamp());

        $this->artisan('messages:prune-orphan-attachments')->assertSuccessful();

        Storage::disk('local')->assertMissing('private/message_attachments/orphan.jpg');
        Storage::disk('local')->assertExists($kept);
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