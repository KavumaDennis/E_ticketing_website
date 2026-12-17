<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Events\MessageDelivered;
use App\Events\MessageSeen;
use App\Events\MessageSent;
use App\Models\Conversation;
use App\Models\EventRecommendation;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\Notification;
use App\Models\User;
use App\Services\AchievementService;
use App\Services\EventCommunityService;
use App\Services\RewardEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Mobile messaging API. Reuses the existing conversation / message schema and
 * semantics from ChatController (participants, blocking, dm_privacy, reactions,
 * read receipts, attachments) rather than duplicating business logic.
 */
class MessageController extends ApiController
{
    private const MAX_UPLOAD_KB = 51200;

    private const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/heic', 'image/heif'];

    private const VIDEO_MIMES = ['video/mp4', 'video/quicktime', 'video/webm', 'video/3gpp', 'video/x-m4v', 'video/x-matroska'];

    // Recorders wrap audio in containers finfo often reports as video/* or generic octet-stream on Windows/Android.
    private const VOICE_MIMES = [
        'audio/*', 'video/mp4', 'video/webm', 'video/3gpp', 'video/quicktime', 'video/x-m4v', 'application/ogg',
    ];

    private const VOICE_EXTENSIONS = ['m4a', 'mp4', 'aac', 'mp3', 'wav', 'ogg', 'opus', 'webm', '3gp', '3gpp', 'amr', 'caf'];

    private const DOCUMENT_MIMES = [
        'application/pdf', 'text/plain', 'text/csv', 'application/rtf', 'text/rtf',
        'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.oasis.opendocument.text', 'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation', 'application/zip', 'application/x-zip-compressed',
    ];

    private const DOCUMENT_EXTENSIONS = ['pdf', 'txt', 'csv', 'rtf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'zip'];

    /**
     * GET /api/v1/conversations
     */
    public function conversations(Request $request): JsonResponse
    {
        $user = $request->user();

        $conversations = Conversation::whereHas('participants', function ($q) use ($user) {
            $q->where('user_id', $user->id)->whereNull('deleted_at');
        })
            ->permanent()
            // Group event threads live in the Communities tab. One-to-one threads
            // that outlived an Event Match still belong to the direct inbox.
            ->where(fn ($q) => $q->whereNull('event_id')->orWhere('is_group', false))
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
            // Inbox order is last activity, not when the thread was opened.
            ->orderByRaw('COALESCE((SELECT MAX(m.created_at) FROM messages m WHERE m.conversation_id = conversations.id AND m.deleted_at IS NULL), conversations.created_at) DESC')
            ->orderByDesc('conversations.id')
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
                ->permanent()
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

        $clearedAt = $conversation->participants()
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->value('cleared_at');

        $messages = $conversation->messages()
            ->when($clearedAt, fn ($q) => $q->where('created_at', '>', $clearedAt))
            ->with(['sender', 'attachments', 'reactions', 'reads', 'deliveries', 'event', 'pulseStream.user', 'pulseStream.event', 'pulseMoment.user', 'pulseMoment.event', 'replyTo.sender'])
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

        // A community thread has its own policy: membership alone is not enough once
        // the organiser closes posting or moves the room into announcements-only.
        $community = null;

        if ($conversation->isCommunity()) {
            $community = EventCommunityService::forEvent($conversation->event)
                ?? EventCommunityService::ensureForEvent($conversation->event);

            $refusal = EventCommunityService::canSend($community, $user);

            if ($refusal !== null) {
                return response()->json([
                    'success' => false,
                    'message' => $refusal,
                    'errors' => [],
                ], 403);
            }
        }

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:5000'],
            'type' => ['required', 'string', Rule::in(['text', 'image', 'video', 'voice', 'document', 'location', 'event_recommendation', 'event_share', 'pulse_stream_share', 'pulse_moment_share', 'attachment'])],
            'event_id' => ['nullable', Rule::exists('events', 'id')],
            'pulse_stream_id' => ['nullable', 'integer', Rule::exists('pulse_streams', 'id')],
            'pulse_moment_id' => ['nullable', 'integer', Rule::exists('pulse_moments', 'id')],
            // A reply can only quote a live message from this same thread; any other id would
            // leak another conversation's text through the reply_to preview.
            'reply_to_id' => ['nullable', 'integer', Rule::exists('messages', 'id')
                ->where('conversation_id', $conversation->id)
                ->whereNull('deleted_at')],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'files' => ['nullable', 'array', 'max:10'],
            'files.*' => ['file', 'max:'.self::MAX_UPLOAD_KB],
            'names' => ['nullable', 'array'],
            'names.*' => ['nullable', 'string', 'max:255'],
            'durations' => ['nullable', 'array'],
            'durations.*' => ['nullable', 'integer', 'min:0', 'max:36000'],
            'widths' => ['nullable', 'array'],
            'widths.*' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'heights' => ['nullable', 'array'],
            'heights.*' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'waveforms' => ['nullable', 'array'],
            'waveforms.*' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($this->isBlockedThread($conversation, $user)) {
            return response()->json([
                'success' => false,
                'message' => 'You can no longer send messages in this conversation.',
                'errors' => [],
            ], 403);
        }

        if (in_array($validated['type'], ['event_recommendation', 'event_share'], true) && empty($validated['event_id'])) {
            return $this->failValidation('event_id is required for event recommendations.');
        }

        if ($validated['type'] === 'pulse_stream_share' && empty($validated['pulse_stream_id'])) {
            return $this->failValidation('pulse_stream_id is required when sharing a livestream.');
        }

        if ($validated['type'] === 'pulse_moment_share' && empty($validated['pulse_moment_id'])) {
            return $this->failValidation('pulse_moment_id is required when sharing an event moment.');
        }

        if (in_array($validated['type'], ['attachment', 'image', 'video', 'voice', 'document'], true) && ! $request->hasFile('files')) {
            return $this->failValidation('files are required for attachment messages.');
        }

        if ($validated['type'] === 'text' && trim((string) ($validated['body'] ?? '')) === '') {
            return $this->failValidation('A text message cannot be empty.');
        }

        if ($validated['type'] === 'location' && (! isset($validated['latitude']) || ! isset($validated['longitude']))) {
            return $this->failValidation('latitude and longitude are required for location messages.');
        }

        $files = $request->hasFile('files') ? array_values($request->file('files')) : [];
        foreach ($files as $file) {
            if ($error = $this->rejectFile($file, $validated['type'])) {
                return $this->failValidation($error);
            }
        }

        // Files land on disk before the row exists; if the transaction fails they would be
        // orphans nobody can reach, so remember them and remove them on the way out.
        $stored = [];

        try {
            $message = DB::transaction(function () use ($conversation, $user, $files, $validated, &$stored) {
                $type = $validated['type'] === 'event_share' ? 'event_recommendation' : $validated['type'];
                $body = isset($validated['body']) ? trim($validated['body']) : null;

                if ($type === 'location') {
                    $body = json_encode([
                        'latitude' => (float) $validated['latitude'],
                        'longitude' => (float) $validated['longitude'],
                        'label' => $validated['body'] ?? null,
                    ]);
                }

                $m = $conversation->messages()->create([
                    'sender_id' => $user->id,
                    'body' => $body === '' ? null : $body,
                    'type' => $type,
                    'event_id' => $validated['event_id'] ?? null,
                    'pulse_stream_id' => $validated['pulse_stream_id'] ?? null,
                    'pulse_moment_id' => $validated['pulse_moment_id'] ?? null,
                    'reply_to_id' => $validated['reply_to_id'] ?? null,
                ]);

                foreach ($files as $index => $file) {
                    $path = $file->store('private/message_attachments', 'local');
                    if (! $path) {
                        throw new \RuntimeException('Attachment could not be stored.');
                    }
                    $stored[] = $path;

                    $m->attachments()->create([
                        'path' => $path,
                        // store() renames to a hash, so keep the label the sender's device knew.
                        'name' => $this->safeName($validated['names'][$index] ?? $file->getClientOriginalName()),
                        'type' => $file->getMimeType() ?: 'application/octet-stream',
                        'size' => $file->getSize(),
                        'duration_seconds' => isset($validated['durations'][$index]) ? (int) $validated['durations'][$index] : null,
                        'width' => isset($validated['widths'][$index]) ? (int) $validated['widths'][$index] : null,
                        'height' => isset($validated['heights'][$index]) ? (int) $validated['heights'][$index] : null,
                        'waveform' => $type === 'voice' ? $this->parseWaveform($validated['waveforms'][$index] ?? null) : null,
                    ]);
                }

                return $m;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        $message->load(['sender', 'attachments', 'event', 'pulseStream.user', 'pulseStream.event', 'pulseMoment.user', 'pulseMoment.event', 'replyTo.sender', 'reads', 'deliveries', 'reactions']);

        // A shared event should also reach the notification centre, but only in a one-to-one
        // thread — a group chat is already the place its members are looking.
        if ($message->type === 'event_recommendation' && $message->event && ! $conversation->is_group) {
            $recipients = User::query()
                ->whereKeyNot($user->id)
                ->whereIn('id', $conversation->participants()->whereNull('deleted_at')->pluck('user_id'))
                ->get();

            foreach ($recipients as $recipient) {
                // One recommendation per (event, referrer, recipient): repeat shares
                // must not be paid twice. Conversion happens when they buy a ticket.
                $recommendation = EventRecommendation::firstOrCreate(
                    [
                        'event_id' => $message->event_id,
                        'referrer_id' => $user->id,
                        'recipient_id' => $recipient->id,
                    ],
                    ['message_id' => $message->id]
                );

                RewardEngine::evaluateRecommendation($user, $recommendation);

                Notification::record(
                    'event_recommendation',
                    $recipient,
                    'Event recommendation',
                    ($user->full_name ?: 'Someone').' shared an event with you: '.$message->event->event_name,
                    $message->event,
                    $user,
                    $message->event->activityPreview() + ['conversation_id' => (int) $conversation->id]
                );
            }
        }

        // A temporary match chat is not in the normal inbox, so a new message has to
        // surface in the notification centre. The body stays out of it: location
        // messages and private introductions must not reach a lock screen.
        if ($conversation->isTemporaryMatch()) {
            $recipients = User::query()
                ->whereKeyNot($user->id)
                ->whereIn('id', $conversation->participants()->whereNull('deleted_at')->pluck('user_id'))
                ->get();

            foreach ($recipients as $recipient) {
                Notification::record(
                    'match_message',
                    $recipient,
                    'New match message',
                    ($user->full_name ?: 'Your match').' sent you a message in Match Chats.',
                    $conversation,
                    $user,
                    [
                        'conversation_id' => (int) $conversation->id,
                        'match_id' => (int) $conversation->match_id,
                        'event_id' => $conversation->event_id ? (int) $conversation->event_id : null,
                    ]
                );
            }
        }

        // Community activity reaches the notification centre, but a muted community
        // is filtered out here rather than in the client. The body is never copied
        // into the notification: it can show up on a lock screen.
        if ($community !== null) {
            RewardEngine::evaluateCommunityMessage($user, $conversation);

            $isAnnouncement = $community->announcement_only || EventCommunityService::isManager($community, $user);

            $recipients = User::whereIn('id', EventCommunityService::notificationRecipients($community, $user))->get();

            foreach ($recipients as $recipient) {
                Notification::record(
                    $isAnnouncement ? 'community_announcement' : 'community_message',
                    $recipient,
                    $isAnnouncement ? 'Community announcement' : 'New community message',
                    $isAnnouncement
                        ? 'New announcement in '.$community->name().'.'
                        : ($user->full_name ?: 'Someone').' posted in '.$community->name().'.',
                    $conversation,
                    $user,
                    [
                        'conversation_id' => (int) $conversation->id,
                        'community_id' => (int) $community->id,
                        'event_id' => (int) $community->event_id,
                    ]
                );
            }
        }

        // Direct messages and normal group chats notify participants so nothing in messaging is missed.
        if (! $conversation->isTemporaryMatch() && $community === null && $message->type !== 'event_recommendation') {
            $recipients = User::query()
                ->whereKeyNot($user->id)
                ->whereIn('id', $conversation->participants()->whereNull('deleted_at')->whereNull('banned_at')->pluck('user_id'))
                ->get();

            $senderLabel = $user->full_name ?: ($user->username ?: 'Someone');
            $snippet = $message->body && $message->type === 'text'
                ? mb_substr($message->body, 0, 90)
                : match ($message->type) {
                    'image' => 'sent a photo',
                    'video' => 'sent a video',
                    'voice' => 'sent a voice note',
                    'document' => 'sent a document',
                    'location' => 'shared a location',
                    'pulse_stream_share' => 'shared a PULSE livestream',
                    'pulse_moment_share' => 'shared a PULSE moment',
                    default => 'sent you a message',
                };

            foreach ($recipients as $recipient) {
                Notification::record(
                    'direct_message',
                    $recipient,
                    $conversation->is_group ? ($conversation->name ?: 'Group message') : 'New message',
                    $message->type === 'text' && $message->body
                        ? $senderLabel.': '.$snippet
                        : $senderLabel.' '.$snippet.'.',
                    $conversation,
                    $user,
                    [
                        'conversation_id' => (int) $conversation->id,
                        'message_id' => (int) $message->id,
                        'comment' => $message->type === 'text' ? $snippet : null,
                    ]
                );
            }
        }

        $this->safeBroadcast(new MessageSent($message), true);

        return $this->ok('Message sent.', [
            'message' => MessageResource::one($message, $user),
        ], 201);
    }

    /**
     * POST /api/v1/conversations/{conversation}/read
     *
     * Reading implies the message reached the device, so a delivery row is written for the
     * same set — otherwise the sender's tick can jump straight from sent to seen and the
     * client never learns the difference.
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

            DB::table('message_deliveries')->updateOrInsert(
                ['message_id' => $messageId, 'user_id' => $user->id],
                ['delivered_at' => now(), 'created_at' => now(), 'updated_at' => now()]
            );
        }

        if ($unread->isNotEmpty()) {
            $this->safeBroadcast(new MessageSeen($conversation->id, $user->id, $unread->all()));
        }

        return $this->ok('Messages marked as read.', [
            'marked' => $unread->count(),
        ]);
    }

    /**
     * POST /api/v1/conversations/{conversation}/delivered  { message_ids? }
     *
     * The client calls this when a conversation is opened: everything from someone else
     * that has not been acknowledged becomes delivered, so the sender sees the grey tick.
     */
    public function markDelivered(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless($this->isParticipant($conversation, $user), 'You are not a participant in this conversation.');

        $validated = $request->validate([
            'message_ids' => ['nullable', 'array'],
            'message_ids.*' => ['integer'],
        ]);

        $pending = $conversation->messages()
            ->where('sender_id', '!=', $user->id)
            ->when(! empty($validated['message_ids']), fn ($q) => $q->whereIn('id', $validated['message_ids']))
            ->whereDoesntHave('deliveries', fn ($q) => $q->where('user_id', $user->id))
            ->pluck('id');

        foreach ($pending as $messageId) {
            DB::table('message_deliveries')->updateOrInsert(
                ['message_id' => $messageId, 'user_id' => $user->id],
                ['delivered_at' => now(), 'created_at' => now(), 'updated_at' => now()]
            );

            $this->safeBroadcast(new MessageDelivered((int) $messageId, $conversation->id, $user->id));
        }

        return $this->ok('Messages marked as delivered.', [
            'marked' => $pending->count(),
        ]);
    }

    /**
     * DELETE /api/v1/messages/{message}
     *
     * Soft delete, sender only: the row survives so the other side's history is intact.
     */
    public function destroy(Request $request, Message $message): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless($this->isParticipant($message->conversation, $user), 'You are not a participant in this conversation.');
        $this->abortUnless((int) $message->sender_id === (int) $user->id, 'You can only delete your own messages.');

        $message->delete();

        return $this->ok('Message deleted.');
    }

    /**
     * GET /api/v1/messages/attachments/{attachment}?viewer=&expires=&signature=
     *
     * Attachments sit on the private disk, so asset('storage/…') could never serve them.
     * React Native cannot attach an Authorization header to <Image>, <Video> or an audio
     * player, so the grant travels as a short-lived signature that also pins the viewer id;
     * participation is still re-checked here on every request.
     */
    public function attachment(Request $request, int $attachment)
    {
        $row = MessageAttachment::find($attachment);
        if (! $row) {
            abort(404, 'Attachment not found.');
        }

        $row->loadMissing('message.conversation');
        $conversation = $row->message?->conversation;
        $viewer = User::find((int) $request->query('viewer'));

        if (! $conversation || ! $viewer || ! $this->isParticipant($conversation, $viewer)) {
            abort(403, 'Not allowed to view this attachment.');
        }

        $root = realpath(Storage::disk('local')->path(''));
        $absolute = realpath(Storage::disk('local')->path($row->path));

        // path() is DB-controlled, but this route has no session behind it — keep reads inside storage/app.
        if (! $root || ! $absolute || ! is_file($absolute) || ! str_starts_with($absolute, $root.DIRECTORY_SEPARATOR)) {
            abort(404, 'Attachment file not found.');
        }

        $name = $row->name ?: basename($row->path);

        // BinaryFileResponse answers Range requests, which is what video and voice seeking need.
        return response()->file($absolute, [
            'Content-Type' => $row->type ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.addslashes($name).'"',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, max-age=300',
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

            // Reactions received are a badge criterion; evaluate the author now and notify them.
            if ($message->sender !== null && (int) $message->sender_id !== (int) $user->id) {
                AchievementService::evaluate($message->sender);

                $senderLabel = $user->full_name ?: ($user->username ?: 'Someone');
                Notification::record(
                    'message_reaction',
                    $message->sender,
                    'Message reaction',
                    $senderLabel.' reacted '.$validated['emoji'].' to your message.',
                    $conversation,
                    $user,
                    [
                        'conversation_id' => (int) $conversation->id,
                        'message_id' => (int) $message->id,
                        'comment' => $message->body ? mb_substr($message->body, 0, 80) : null,
                    ]
                );
            }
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

        // user_reports.reason is VARCHAR(255); anything longer was a 500, not a 422.
        $validated = $request->validate(['reason' => 'nullable|string|max:255']);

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
        $this->abortUnless($this->isParticipant($conversation, $user), 'You are not a participant in this conversation.');

        if ($conversation->is_group) {
            return $this->failValidation('You cannot block a group conversation.');
        }

        $participant = $conversation->participants()
            ->where('user_id', '!=', $user->id)
            ->first();

        if (! $participant) {
            return $this->ok('Nothing to block.');
        }

        $targetId = (int) $participant->user_id;

        DB::table('user_blocks')->updateOrInsert(
            ['blocker_id' => $user->id, 'blocked_id' => $targetId],
            ['created_at' => now(), 'updated_at' => now()]
        );

        // Keep block behavior consistent with UserController::block (sever both follow directions).
        \App\Models\UserFollow::where(function ($q) use ($user, $targetId) {
            $q->where('follower_id', $user->id)->where('following_id', $targetId);
        })->orWhere(function ($q) use ($user, $targetId) {
            $q->where('follower_id', $targetId)->where('following_id', $user->id);
        })->delete();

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
        return $conversation->participants()
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->whereNull('banned_at')
            ->exists();
    }

    /** A one-to-one thread goes read-only as soon as either side blocks the other. */
    private function isBlockedThread(Conversation $conversation, User $user): bool
    {
        if ($conversation->is_group) {
            return false;
        }

        $otherIds = $conversation->participants()->where('user_id', '!=', $user->id)->pluck('user_id');

        return DB::table('user_blocks')
            ->where(fn ($q) => $q->where('blocker_id', $user->id)->whereIn('blocked_id', $otherIds))
            ->orWhere(fn ($q) => $q->whereIn('blocker_id', $otherIds)->where('blocked_id', $user->id))
            ->exists();
    }

    /**
     * Server-side media policy. The mime is sniffed from the bytes by Symfony, never taken
     * from the client's Content-Type, and each message type only accepts its own family.
     */
    private function rejectFile(\Illuminate\Http\UploadedFile $file, string $type): ?string
    {
        $mime = strtolower((string) $file->getMimeType());
        $kb = (int) ceil(($file->getSize() ?: 0) / 1024);
        $extension = strtolower((string) $file->getClientOriginalExtension());

        $policies = [
            'image' => [self::IMAGE_MIMES, 15 * 1024, 'Photos'],
            'video' => [self::VIDEO_MIMES, self::MAX_UPLOAD_KB, 'Videos'],
            'voice' => [self::VOICE_MIMES, 15 * 1024, 'Voice notes'],
            'document' => [self::DOCUMENT_MIMES, 25 * 1024, 'Documents'],
        ];

        $matches = function (array $allowed) use ($mime): bool {
            foreach ($allowed as $pattern) {
                if ($pattern === $mime || (str_ends_with($pattern, '/*') && str_starts_with($mime, rtrim($pattern, '*')))) {
                    return true;
                }
            }

            return false;
        };

        if ($type === 'attachment') {
            foreach ($policies as [$allowed, $maxKb]) {
                if ($matches($allowed)) {
                    return $kb > $maxKb ? 'That file is too large to send.' : null;
                }
            }

            return 'That file type cannot be sent.';
        }

        if (! isset($policies[$type])) {
            return 'Files can only be attached to media messages.';
        }

        [$allowed, $maxKb, $label] = $policies[$type];

        // Some office formats sniff as a bare zip or octet-stream; accept them only under a known document extension.
        $genericDocument = $type === 'document'
            && in_array($mime, ['application/zip', 'application/octet-stream'], true)
            && in_array($extension, self::DOCUMENT_EXTENSIONS, true);

        // Mobile recorders (Android/iOS expo-audio .m4a / .3gp / .aac) often sniff as octet-stream on Windows/Linux PHP finfo.
        $genericVoice = $type === 'voice'
            && in_array($mime, ['application/octet-stream', 'application/mp4', 'binary/octet-stream'], true)
            && in_array($extension, self::VOICE_EXTENSIONS, true);

        if (! $matches($allowed) && ! $genericDocument && ! $genericVoice) {
            return "{$label} must be a supported format (received {$mime}).";
        }

        if ($kb > $maxKb) {
            return sprintf('%s can be at most %d MB.', $label, (int) ($maxKb / 1024));
        }

        return null;
    }

    private function safeName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        // Display label only — the stored path is always the hashed name from store().
        $clean = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '', basename(str_replace('\\', '/', $name))) ?? '');

        return $clean === '' ? null : mb_substr($clean, 0, 255);
    }

    /** @return array<int,int>|null  0–100 amplitudes, at most 64 bars */
    private function parseWaveform(?string $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || $decoded === []) {
            return null;
        }

        $bars = [];
        foreach (array_slice(array_values($decoded), 0, 64) as $value) {
            if (! is_numeric($value)) {
                return null;
            }
            $num = (float) $value;
            // Mobile sends normalized 0..1 floats; convert to 0..100 integer bars cleanly.
            $scaled = ($num > 0.0 && $num <= 1.0) ? $num * 100.0 : $num;
            $bars[] = max(0, min(100, (int) round($scaled)));
        }

        return $bars;
    }

    private function canMessage(User $user, User $recipient): bool
    {
        return $user->canDirectMessage($recipient);
    }

    private function safeBroadcast(object $event, bool $toOthers = false): void
    {
        try {
            $pending = broadcast($event);
            if ($toOthers) {
                $pending->toOthers();
            }
        } catch (\Throwable $e) {
            Log::debug('Messaging broadcast skipped (realtime server unavailable)', [
                'event' => $event::class,
                'error' => $e->getMessage(),
            ]);
        }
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