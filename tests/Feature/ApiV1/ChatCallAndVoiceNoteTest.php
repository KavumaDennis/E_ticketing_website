<?php

namespace Tests\Feature\ApiV1;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatCallAndVoiceNoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_voice_note_upload_with_m4a_octet_stream_and_normalized_waveform_succeeds(): void
    {
        Storage::fake('local');

        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $conversation = Conversation::create(['is_group' => false]);
        $conversation->participants()->createMany([
            ['user_id' => $alice->id, 'role' => 'member'],
            ['user_id' => $bob->id, 'role' => 'member'],
        ]);

        // Simulate an Android/iOS .m4a recording whose raw bytes sniff as application/octet-stream.
        $file = UploadedFile::fake()->createWithContent('voice-12345.m4a', str_repeat('M4ADATA', 64));

        Sanctum::actingAs($alice);
        $res = $this->post("/api/v1/conversations/{$conversation->id}/messages", [
            'type' => 'voice',
            'files' => [$file],
            'names' => ['voice-12345.m4a'],
            'durations' => [7],
            'waveforms' => [json_encode([0.12, 0.45, 0.88, 0.34])],
        ])->assertCreated();

        $waveform = $res->json('data.message.attachments.0.waveform');
        $this->assertEquals([12, 45, 88, 34], $waveform);
        $this->assertEquals(7, $res->json('data.message.attachments.0.duration'));
    }

    public function test_voice_and_video_call_lifecycle_logs_call_history_in_thread(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $conversation = Conversation::create(['is_group' => false]);
        $conversation->participants()->createMany([
            ['user_id' => $alice->id, 'role' => 'member'],
            ['user_id' => $bob->id, 'role' => 'member'],
        ]);

        // Alice initiates a video call
        Sanctum::actingAs($alice);
        $init = $this->postJson("/api/v1/conversations/{$conversation->id}/calls", [
            'call_type' => 'video',
        ])->assertCreated();

        $callId = $init->json('data.call.id');
        $this->assertEquals('ringing', $init->json('data.call.status'));
        $this->assertNotEmpty($init->json('data.credentials.room_name'));

        // Bob polls incoming calls and sees Alice's ringing call
        Sanctum::actingAs($bob);
        $this->getJson('/api/v1/calls/incoming')
            ->assertOk()
            ->assertJsonPath('data.call.id', $callId)
            ->assertJsonPath('data.call.call_type', 'video');

        // Bob accepts the call
        $this->postJson("/api/v1/calls/{$callId}/accept")
            ->assertOk()
            ->assertJsonPath('data.call.status', 'active');

        // Alice ends the call -> logs call message in the conversation
        Sanctum::actingAs($alice);
        $this->postJson("/api/v1/calls/{$callId}/end")
            ->assertOk()
            ->assertJsonPath('data.call.status', 'ended');

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'type' => 'call',
        ]);
    }
}
