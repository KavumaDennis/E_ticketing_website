<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Events\MessageSent;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Mobile messaging API. Reuses the existing conversation / message schema and
 * semantics from ChatController (participants, blocking, dm_privacy, reactions,
 * read receipts, attachments) rather than duplicating business logic.
 */
class MessageController extends ApiController
{
    /**
     * GET /api/v1/conversations
     */
    public function conversations(Request $request): JsonResponse
    {
        $user = $request->user();

        $conversations = Conversation::whereHas('participants', function ($q) use ($user) {
            $q->where('user_id', $user->id)->whereNull('deleted_at');
        })
            ->with([
                'event',
                'participants' => fn ($q) => $q->whereNull('deleted_at'),
                'participants.user',
                'lastMessage.sender',
            ])
            ->withCount([
                'messages as unread_messages_count' => function ($q) use ($user) {
                    $q->where('sender_id', '!=', $user->id)
                        ->whereDoesntHave('reads', fn ($read) => $read->where('user_id', $user->id));
                },
            ])
            ->latest()
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        $items = $conversations->items();

        // Attach unread count to each item without adding it to metadata.
        $data = array_map(function (Conversation $conversation) use ($user) {
            $item = array_merge(
                ConversationResource::one($conversation, $user),
                ['unread_messages_count' => (int) $conversation->unread_messages_count]
            );

            return $item;
        }, $items);

        return $this->paged($conversations, 'Conversations retrieved successfully.', [
            'conversations' => $data,
        ]);
    }

    /**
     * POST /api/v1/conversations  { recipient_id }
     */
    public function createConversation(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'recipient_id' => ['required', 'integer', Rule::exists('users', 'id')],
        ]);

        $recipient = User::findOrFail($validated['recipient_id']);

        if (! $this->canMessage($user, $recipient)) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot start a conversation with this user.',
                'errors' => [],
            ], 403);
        }

        $conversation = DB::transaction(function () use ($user, $recipient) {
            $existing = Conversation::query()
                ->where('is_group', false)
                ->whereHas('participants', fn ($q) => $q->where('user_id', $user->id))
                ->whereHas('participants', fn ($q) => $q->where('user_id', $recipient->id))
                ->first();

            if ($existing) {
                $existing->participants()
                    ->whereIn('user_id', [$user->id, $recipient->id])
                    ->update(['deleted_at' => null, 'cleared_at' => null]);

                return $existing;
            }

            $conv = Conversation::create(['is_group' => false, 'name' => null, 'event_id' => null]);
            $conv->participants()->createMany([
                ['user_id' => $user->id, 'role' => 'member'],
                ['user_id' => $recipient->id, 'role' => 'member'],
            ]);

            return $conv;
        });

        $conversation->loadMissing([
            'event',
            'participants' => fn ($q) => $q->whereNull('deleted_at'),
            'participants.user',
            'lastMessage.sender',
        ]);

        return $this->ok('Conversation ready.', [
            'conversation' => ConversationResource::one($conversation, $user),
        ], 201);
    }
/**
     * GET /api/v1/conversations/{conversation}/messages
     */
    public function messages(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless($this->isParticipant($conversation, $user), 'You are not a participant in this conversation.');

        $page = (int) ($request->integer('page', 1) ?: 1);
        $perPage = (int) ($request->integer('per_page', 50) ?: 50);

        $messages = $conversation->messages()
            ->with(['sender', 'attachments', 'reactions', 'reads', 'event', 'replyTo.sender'])
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $items = array_reverse(MessageResource::many($messages->items(), $user));

        return response()->json([
            'success' => true,
            'message' => 'Messages retrieved successfully.',
            'data' => ['messages' => $items],
            'meta' => [
                'current_page' => $messages->currentPage(),
                'last_page' => $messages->lastPage(),
                'per_page' => $messages->perPage(),
                'total' => $messages->total(),
            ],
        ]);
    }

    /**
     * POST /api/v1/conversations/{conversation}/messages
     */
    public function sendMessage(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless($this->isParticipant($conversation, $user), 'You are not a participant in this conversation.');

        $validated = $request->validate([
            'body' => ['nullable', 'string'],
            'type' => ['required', 'string', Rule::in(['text', 'image', 'video', 'voice', 'document', 'location', 'event_recommendation', 'event_share', 'attachment'])],
            'event_id' => ['nullable', Rule::exists('events', 'id')],
            'reply_to_id' => ['nullable', Rule::exists('messages', 'id')],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'files' => ['nullable', 'array'],
            'files.*' => ['file', 'max:51200'],
        ]);

        if (in_array($validated['type'], ['event_recommendation', 'event_share'], true) && empty($validated['event_id'])) {
            return $this->failValidation('event_id is required for event recommendations.');
        }

        if (in_array($validated['type'], ['attachment', 'image', 'video', 'voice', 'document'], true) && ! $request->hasFile('files')) {
            return $this->failValidation('files are required for attachment messages.');
        }

        if ($validated['type'] === 'location' && (empty($validated['latitude']) || empty($validated['longitude']))) {
            return $this->failValidation('latitude and longitude are required for location messages.');
        }
$message = DB::transaction(function () use ($conversation, $user, $request, $validated) {
            $type = $validated['type'] === 'event_share' ? 'event_recommendation' : $validated['type'];
            $body = $validated['body'] ?? null;

            if ($type === 'location') {
                $body = json_encode([
                    'latitude' => (float) $validated['latitude'],
                    'longitude' => (float) $validated['longitude'],
                    'label' => $validated['body'] ?? null,
                ]);
            }

            $m = $conversation->messages()->create([
                'sender_id' => $user->id,
                'body' => $body,
                'type' => $type,
                'event_id' => $validated['event_id'] ?? null,
                'reply_to_id' => $validated['reply_to_id'] ?? null,
            ]);

            if ($request->hasFile('files')) {
                foreach ($request->file('files') as $file) {
                    $path = $file->store('private/message_attachments', 'local');
                    $m->attachments()->create([
                        'path' => $path,
                        'type' => $file->getMimeType() ?: 'application/octet-stream',
                        'size' => $file->getSize(),
                    ]);
                }
            }

            return $m;
        });

        $message->load(['sender', 'attachments', 'event', 'replyTo.sender', 'reads', 'deliveries', 'reactions']);

        broadcast(new MessageSent($message))->toOthers();

        return $this->ok('Message sent.', [
            'message' => MessageResource::one($message, $user),
        ], 201);
    }

    /**
     * POST /api/v1/conversations/{conversation}/read
     */
    public function markRead(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless($this->isParticipant($conversation, $user), 'You are not a participant in this conversation.');

        $unread = $conversation->messages()
            ->where('sender_id', '!=', $user->id)
            ->whereDoesntHave('reads', fn ($q) => $q->where('user_id', $user->id))
            ->pluck('id');

        foreach ($unread as $messageId) {
            \App\Models\MessageRead::firstOrCreate([
                'message_id' => $messageId,
                'user_id' => $user->id,
            ], ['read_at' => now()]);
        }

        return $this->ok('Messages marked as read.', [
            'marked' => $unread->count(),
        ]);
    }

    /**
     * POST /api/v1/messages/{message}/react  { emoji }
     */
    public function react(Request $request, Message $message): JsonResponse
    {
        $user = $request->user();
        $conversation = $message->conversation;
        $this->abortUnless($this->isParticipant($conversation, $user), 'You are not a participant in this conversation.');

        $validated = $request->validate([
            'emoji' => 'required|string|max:16',
        ]);

        $existing = \App\Models\MessageReaction::where('message_id', $message->id)
            ->where('user_id', $user->id)
            ->where('emoji', $validated['emoji'])
            ->first();

        if ($existing) {
            $existing->delete();
            $reacted = false;
        } else {
            \App\Models\MessageReaction::updateOrCreate(
                ['message_id' => $message->id, 'user_id' => $user->id],
                ['emoji' => $validated['emoji']]
            );
            $reacted = true;
        }

        return $this->ok('Reaction updated.', [
            'reacted' => $reacted,
        ]);
    }

    /**
     * POST /api/v1/messages/{message}/report
     */
    public function reportMessage(Request $request, Message $message): JsonResponse
    {
        $user = $request->user();
        $conversation = $message->conversation;
        $this->abortUnless($this->isParticipant($conversation, $user), 'You are not a participant in this conversation.');

        $validated = $request->validate(['reason' => 'nullable|string|max:1000']);

        DB::table('user_reports')->insert([
            'reporter_id' => $user->id,
            'message_id' => $message->id,
            'reason' => $validated['reason'] ?? null,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->ok('Message reported.');
    }

    /**
     * POST /api/v1/conversations/{conversation}/block
     */
    public function blockConversation(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $participant = $conversation->participants()
            ->where('user_id', '!=', $user->id)
            ->first();

        if (! $participant) {
            return $this->ok('Nothing to block.');
        }

        DB::table('user_blocks')->updateOrInsert(
            ['blocker_id' => $user->id, 'blocked_id' => $participant->user_id],
            ['created_at' => now(), 'updated_at' => now()]
        );

        return $this->ok('User blocked.');
    }

    /**
     * GET /api/v1/conversations/{conversation}
     */
    public function conversationInfo(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless($this->isParticipant($conversation, $user), 'You are not a participant in this conversation.');

        $conversation->loadMissing(['event', 'participants.user', 'lastMessage.sender']);

        return $this->ok('Conversation retrieved successfully.', [
            'conversation' => ConversationResource::one($conversation, $user),
        ]);
    }

    private function isParticipant(Conversation $conversation, User $user): bool
    {
        return $conversation->participants()->where('user_id', $user->id)->whereNull('deleted_at')->exists();
    }

    private function canMessage(User $user, User $recipient): bool
    {
        if ((int) $user->id === (int) $recipient->id) {
            return false;
        }

        if ($user->hasBlocked($recipient->id) || $recipient->hasBlocked($user->id)) {
            return false;
        }

        if (! ($recipient->dm_privacy_mode ?? true)) {
            return true;
        }

        $followsUser = $user->isFollowing($recipient->id);
        $followsOrganizerOwner = $user->followedOrganizers()
            ->where('organizers.user_id', $recipient->id)
            ->exists();

        return $followsUser || $followsOrganizerOwner;
    }

    private function failValidation(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [],
        ], 422);
    }
}