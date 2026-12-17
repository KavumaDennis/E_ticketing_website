<?php

namespace Tests\Feature\ApiV1;

use App\Models\Conversation;
use App\Models\Event;
use App\Models\EventMatch;
use App\Models\MatchAvailability;
use App\Models\MatchingGroup;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\Organizer;
use App\Models\Ticket;
use App\Models\TicketPurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Temporary match chats, mutual confirmation and the atomic transfer into ordinary
 * messaging. Covers spec checks 7-10 and 14.
 */
class MatchChatTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->owner = User::factory()->create(['email_verified_at' => now()]);
        $organizer = Organizer::factory()->create(['user_id' => $this->owner->id]);
        $this->event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'event_name' => 'Match Chat Event',
            'event_date' => now()->toDateString(),
            'start_time' => now()->subHour()->format('H:i:s'),
            'end_time' => now()->addHours(6)->format('H:i:s'),
        ]);
    }

    private function user(): User
    {
        return User::factory()->create(['email_verified_at' => now()]);
    }

    private function onboard(User $user): void
    {
        $purchase = TicketPurchase::create([
            'user_id' => $user->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'total' => 10000,
            'currency' => 'UGX',
            'status' => 'paid',
            'paid_at' => now(),
            'payment_method' => 'flutterwave',
        ]);

        $ticket = Ticket::create([
            'ticket_purchase_id' => $purchase->id,
            'event_id' => $this->event->id,
            'ticket_code' => 'T'.strtoupper(substr(md5((string) $user->id.microtime()), 0, 11)),
            'ticket_type' => 'regular',
            'quantity' => 1,
        ]);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/check-in", ['code' => $ticket->ticket_code])
            ->assertStatus(201);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/availability", [
                'party_type' => 'solo', 'note' => 'Say hi.', 'interests' => ['music'],
            ])->assertStatus(200);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/media", [
                'media' => UploadedFile::fake()->image('me.jpg', 600, 800), 'type' => 'image',
            ])->assertStatus(201);
    }

    /** Two onboarded people who have liked each other, yielding a live temporary chat. */
    private function matchedPair(): array
    {
        $a = $this->user();
        $b = $this->user();
        $this->onboard($a);
        $this->onboard($b);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $b->id, 'action' => 'like',
            ])->assertStatus(200);

        $matchId = $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $a->id, 'action' => 'like',
            ])->assertStatus(201)->json('data.match.id');

        return [$a, $b, EventMatch::find($matchId)];
    }

    public function test_temporary_chat_reuses_messaging_for_text_voice_and_images(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $conversationId = $match->conversation_id;

        $textId = $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversationId}/messages", [
                'type' => 'text', 'body' => 'Found you at the bar.',
            ])->assertStatus(201)->json('data.message.id');

        $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversationId}/messages", [
                'type' => 'voice',
                'files' => [UploadedFile::fake()->create('note.m4a', 40, 'audio/mp4')],
                'durations' => [6],
            ])->assertStatus(201);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversationId}/messages", [
                'type' => 'image',
                'files' => [UploadedFile::fake()->image('selfie.jpg', 400, 400)],
                'reply_to_id' => $textId,
            ])->assertStatus(201);

        $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversationId}/read")
            ->assertStatus(200);

        $messages = $this->actingAs($a, 'sanctum')
            ->getJson("/api/v1/conversations/{$conversationId}/messages")
            ->assertStatus(200)
            ->json('data.messages');

        $this->assertCount(3, $messages);
        $this->assertSame(3, Message::where('conversation_id', $conversationId)->count());
    }

    public function test_one_sided_confirmation_does_not_transfer(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $conversationId = $match->conversation_id;

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/confirm")
            ->assertStatus(200)
            ->assertJsonPath('data.confirmed', false)
            ->assertJsonPath('data.waiting_for.0', $b->id);

        $this->assertSame(EventMatch::STATUS_AWAITING, $match->fresh()->status);
        $this->assertNotNull(Conversation::find($conversationId)->match_id);
        $this->assertNull($match->fresh()->permanent_conversation_id);

        $inboxIds = collect($this->actingAs($b, 'sanctum')
            ->getJson('/api/v1/conversations')->json('data.conversations'))->pluck('id')->all();
        $this->assertNotContains($conversationId, $inboxIds);
    }

    public function test_mutual_confirmation_transfers_history_attachments_and_timestamps(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $conversationId = $match->conversation_id;

        $sentAt = now()->subMinutes(30);
        $messageId = $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversationId}/messages", [
                'type' => 'text', 'body' => 'Keep talking after tonight?',
            ])->assertStatus(201)->json('data.message.id');

        Message::whereKey($messageId)->update(['created_at' => $sentAt, 'updated_at' => $sentAt]);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversationId}/messages", [
                'type' => 'image',
                'files' => [UploadedFile::fake()->image('photo.jpg', 400, 400)],
            ])->assertStatus(201);

        $attachment = MessageAttachment::whereIn(
            'message_id', Message::where('conversation_id', $conversationId)->select('id')
        )->first();
        $this->assertNotNull($attachment);
        $attachmentPath = $attachment->path;

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/confirm")->assertStatus(200);

        $result = $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/confirm")
            ->assertStatus(200)
            ->assertJsonPath('data.confirmed', true);

        $permanentId = $result->json('data.conversation_id');
        $fresh = $match->fresh();

        $this->assertSame(EventMatch::STATUS_CONFIRMED, $fresh->status);
        $this->assertSame($permanentId, (int) $fresh->permanent_conversation_id);
        $this->assertNull($fresh->conversation_id);
        $this->assertNull(Conversation::find($permanentId)->match_id);

        // Same message ids, same timestamps, same attachment rows and files.
        $moved = Message::find($messageId);
        $this->assertSame($permanentId, (int) $moved->conversation_id);
        $this->assertSame($sentAt->toDateTimeString(), $moved->created_at->toDateTimeString());
        $this->assertSame($attachmentPath, MessageAttachment::find($attachment->id)->path);
        Storage::disk('local')->assertExists($attachmentPath);
        $this->assertSame(2, Message::where('conversation_id', $permanentId)->count());

        // Now visible in both ordinary inboxes.
        foreach ([$a, $b] as $participant) {
            $ids = collect($this->actingAs($participant, 'sanctum')
                ->getJson('/api/v1/conversations')->json('data.conversations'))->pluck('id')->all();
            $this->assertContains($permanentId, $ids);
        }

        // And gone from Match Chats.
        $this->actingAs($a, 'sanctum')
            ->getJson('/api/v1/match/conversations')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data.conversations');
    }

    public function test_transfer_reuses_an_existing_permanent_thread_without_duplicating(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $temporaryId = $match->conversation_id;

        // They already DM each other outside the event.
        $b->update(['dm_privacy_mode' => false]);
        $existingId = $this->actingAs($a, 'sanctum')
            ->postJson('/api/v1/conversations', ['recipient_id' => $b->id])
            ->assertStatus(201)->json('data.conversation.id');

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/conversations/{$temporaryId}/messages", [
                'type' => 'text', 'body' => 'From the match chat.',
            ])->assertStatus(201);

        $this->actingAs($a, 'sanctum')->postJson("/api/v1/match/matches/{$match->id}/confirm");
        $result = $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/confirm")
            ->assertStatus(200)->assertJsonPath('data.confirmed', true);

        $this->assertSame($existingId, $result->json('data.conversation_id'));
        $this->assertSame(1, Message::where('conversation_id', $existingId)->count());
        $this->assertSame('From the match chat.', Message::where('conversation_id', $existingId)->first()->body);
        $this->assertDatabaseMissing('conversations', ['id' => $temporaryId]);

        $permanentCount = Conversation::permanent()->where('is_group', false)
            ->whereHas('participants', fn ($q) => $q->where('user_id', $a->id))
            ->whereHas('participants', fn ($q) => $q->where('user_id', $b->id))
            ->count();
        $this->assertSame(1, $permanentCount);
    }

    public function test_ending_an_unconfirmed_match_destroys_the_thread_for_everyone(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $conversationId = $match->conversation_id;

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/conversations/{$conversationId}/messages", [
                'type' => 'image',
                'files' => [UploadedFile::fake()->image('private.jpg', 400, 400)],
            ])->assertStatus(201);

        $path = MessageAttachment::whereIn(
            'message_id', Message::where('conversation_id', $conversationId)->select('id')
        )->first()->path;
        Storage::disk('local')->assertExists($path);

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/end")
            ->assertStatus(200)
            ->assertJsonPath('data.match.status', 'ended');

        $this->assertDatabaseMissing('conversations', ['id' => $conversationId]);
        $this->assertSame(0, Message::where('conversation_id', $conversationId)->count());
        Storage::disk('local')->assertMissing($path);

        $fresh = $match->fresh();
        $this->assertSame(EventMatch::STATUS_ENDED, $fresh->status);
        $this->assertSame($a->id, $fresh->ended_by);
        $this->assertNull($fresh->conversation_id);
        $this->assertNull($fresh->permanent_conversation_id);

        // Neither side can reach the destroyed thread through the ordinary inbox.
        foreach ([$a, $b] as $participant) {
            $this->actingAs($participant, 'sanctum')
                ->getJson("/api/v1/conversations/{$conversationId}/messages")
                ->assertStatus(404);
        }
    }

    public function test_outsiders_cannot_confirm_or_end_a_match(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $stranger = $this->user();

        $this->actingAs($stranger, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/confirm")->assertStatus(403);
        $this->actingAs($stranger, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/end")->assertStatus(403);
        $this->actingAs($stranger, 'sanctum')
            ->getJson("/api/v1/match/matches/{$match->id}")->assertStatus(403);
    }

    public function test_people_can_rediscover_each_other_after_ending_and_start_a_fresh_chat(): void
    {
        [$a, $b, $match] = $this->matchedPair();
        $firstConversation = $match->conversation_id;

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/match/matches/{$match->id}/end")->assertStatus(200);

        // Ending does not hide either card while the event is still running.
        $cards = $this->actingAs($a, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/discover")
            ->assertStatus(200)->json('data.cards');

        $this->assertCount(1, $cards);
        $this->assertSame($b->id, $cards[0]['target_id']);

        $newMatchId = $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $b->id, 'action' => 'like',
            ])->assertStatus(200)->json('data.match');

        // A one-sided like is not a match yet; the reciprocal like opens a brand new thread.
        $this->assertNull($newMatchId);

        $secondId = $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'user', 'target_id' => $a->id, 'action' => 'like',
            ])->assertStatus(201)->json('data.match.id');

        $second = EventMatch::find($secondId);
        $this->assertNotSame($match->id, $second->id);
        $this->assertNotSame($firstConversation, $second->conversation_id);
        $this->assertSame(0, Message::where('conversation_id', $second->conversation_id)->count());
    }

    public function test_group_match_requires_every_member_to_confirm(): void
    {
        $a = $this->user();
        $b = $this->user();
        $c = $this->user();
        $this->onboard($a);
        $this->onboard($b);
        $this->onboard($c);

        $groupId = $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/groups", ['name' => 'Trio'])
            ->assertStatus(201)->json('data.group.id');

        foreach ([$b, $c] as $member) {
            $this->actingAs($member, 'sanctum')
                ->postJson("/api/v1/match/groups/{$groupId}/join")->assertStatus(200);
        }

        $outsider = $this->user();
        $this->onboard($outsider);

        $matchId = $this->actingAs($outsider, 'sanctum')
            ->postJson("/api/v1/events/{$this->event->id}/match/swipe", [
                'target_type' => 'group', 'target_id' => $groupId, 'action' => 'like',
            ])->assertStatus(201)->json('data.match.id');

        $match = EventMatch::find($matchId);
        $this->assertSame(EventMatch::KIND_GROUP, $match->kind);
        $conversationId = $match->conversation_id;
        $this->assertSame(4, Conversation::find($conversationId)->participants()->count());

        // Two of four confirm: still temporary.
        $this->actingAs($outsider, 'sanctum')->postJson("/api/v1/match/matches/{$matchId}/confirm")->assertStatus(200);
        $this->actingAs($a, 'sanctum')->postJson("/api/v1/match/matches/{$matchId}/confirm")->assertStatus(200);
        $this->assertSame(EventMatch::STATUS_AWAITING, $match->fresh()->status);
        $this->assertNotNull(Conversation::find($conversationId)->match_id);

        $this->actingAs($b, 'sanctum')->postJson("/api/v1/match/matches/{$matchId}/confirm")->assertStatus(200);
        $result = $this->actingAs($c, 'sanctum')
            ->postJson("/api/v1/match/matches/{$matchId}/confirm")
            ->assertStatus(200)->assertJsonPath('data.confirmed', true);

        $this->assertSame(EventMatch::STATUS_CONFIRMED, $match->fresh()->status);
        $this->assertNull(Conversation::find($result->json('data.conversation_id'))->match_id);
    }

    public function test_event_end_expires_unconfirmed_chats_but_preserves_confirmed_ones(): void
    {
        [$a, $b, $unconfirmed] = $this->matchedPair();
        $tempId = $unconfirmed->conversation_id;

        $this->actingAs($a, 'sanctum')
            ->postJson("/api/v1/conversations/{$tempId}/messages", ['type' => 'text', 'body' => 'Temporary.'])
            ->assertStatus(201);

        // A second pair that confirms before the event ends.
        [$c, $d, $confirmed] = $this->matchedPair();
        $this->actingAs($c, 'sanctum')->postJson("/api/v1/match/matches/{$confirmed->id}/confirm");
        $permanentId = $this->actingAs($d, 'sanctum')
            ->postJson("/api/v1/match/matches/{$confirmed->id}/confirm")
            ->assertStatus(200)->json('data.conversation_id');

        $this->actingAs($c, 'sanctum')
            ->postJson("/api/v1/conversations/{$permanentId}/messages", ['type' => 'text', 'body' => 'Permanent.'])
            ->assertStatus(201);

        // The event finishes.
        $this->event->update([
            'event_date' => now()->subDays(2)->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '12:00:00',
        ]);

        $this->artisan('matching:expire', ['--event' => $this->event->id])->assertSuccessful();

        $this->assertSame(EventMatch::STATUS_EXPIRED, $unconfirmed->fresh()->status);
        $this->assertDatabaseMissing('conversations', ['id' => $tempId]);
        $this->assertSame(0, Message::where('conversation_id', $tempId)->count());

        $this->assertSame(EventMatch::STATUS_CONFIRMED, $confirmed->fresh()->status);
        $this->assertDatabaseHas('conversations', ['id' => $permanentId, 'match_id' => null]);
        $this->assertSame('Permanent.', Message::where('conversation_id', $permanentId)->first()->body);

        // Discovery is disabled and the captured media is gone.
        $this->actingAs($a, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/discover")->assertStatus(403);

        $availability = MatchAvailability::where('event_id', $this->event->id)->where('user_id', $a->id)->first();
        $this->assertSame(MatchAvailability::STATUS_EXPIRED, $availability->status);
        $this->assertNull($availability->media_path);

        $this->actingAs($a, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/match/me")
            ->assertStatus(200)
            ->assertJsonPath('data.state', 'event_matching_expired');
    }
}