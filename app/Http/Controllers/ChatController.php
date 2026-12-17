<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Event;
use App\Models\MessageAttachment;
use App\Models\MessageReaction;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ChatController extends Controller
{
    public function index()
    {
        \App\Models\Experience::where('expires_at', '<=', now())->delete();
        $user = auth()->user();

        $conversations = Conversation::whereHas('participants', function ($query) use ($user) {
            $query->where('user_id', $user->id)->whereNull('deleted_at');
        })
            ->permanent()
            ->with([
                'event',
                'participants' => fn($query) => $query->whereNull('deleted_at'),
                'participants.user',
                'lastMessage.sender',
            ])
            ->withCount([
                'messages as unread_messages_count' => function ($query) use ($user) {
                    $query->where('sender_id', '!=', $user->id)
                        ->whereDoesntHave('reads', fn($read) => $read->where('user_id', $user->id));
                },
            ])
            ->get()
            ->sortByDesc(function ($conv) use ($user) {
                $participant = $conv->participants->firstWhere('user_id', $user->id);

                return $participant?->pinned_at
                    ? now()->addYears(10)
                    : ($conv->lastMessage ? $conv->lastMessage->created_at : $conv->created_at);
            });

        $normalConversations = $conversations
            ->filter(fn($conversation) => ! $conversation->participants->firstWhere('user_id', $user->id)?->archived_at)
            ->values();

        $archivedConversations = $conversations
            ->filter(fn($conversation) => (bool) $conversation->participants->firstWhere('user_id', $user->id)?->archived_at)
            ->values();

        $openConversationId = request()->integer('conversation');

        return view('dashboard.messages', compact(
            'conversations',
            'normalConversations',
            'archivedConversations',
            'openConversationId'
        ));
    }

    public function recipients(Request $request)
    {
        $user = $request->user();

        $followedUserIds = $user->following()->pluck('following_id')->all();

        $followedOrganizerOwnerIds = $user->followedOrganizers()
            ->whereNotNull('organizers.user_id')
            ->pluck('organizers.user_id')
            ->all();

        $eligibleIds = collect([...$followedUserIds, ...$followedOrganizerOwnerIds])
            ->filter()
            ->unique()
            ->reject(fn($id) => (int) $id === (int) $user->id)
            ->values();

        $recipients = User::query()
            ->whereIn('id', $eligibleIds)
            ->select(['id', 'first_name', 'last_name', 'username', 'profile_pic', 'avatar'])
            ->orderBy('first_name')
            ->limit(200)
            ->get()
            ->map(function (User $u) {
                $avatarPath = $u->profile_pic ?? $u->avatar;
                $avatarUrl = $avatarPath ? asset('storage/' . ltrim($avatarPath, '/')) : asset('default.png');

                return [
                    'id' => $u->id,
                    'name' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->username ?? 'Unknown'),
                    'username' => $u->username,
                    'avatar' => $avatarUrl,
                ];
            });

        return response()->json([
            'data' => $recipients,
        ]);
    }

    public function eventSearch(Request $request)
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $q = trim((string) $request->input('q', ''));

        $events = \App\Models\Event::query()
            ->with('organizer:id,business_name,user_id,organizer_image')
            ->withCount('likes')
            ->whereDate('event_date', '>=', now()->toDateString())
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($sub) use ($q) {
                    $sub->where('event_name', 'like', "%{$q}%")
                        ->orWhere('location', 'like', "%{$q}%")
                        ->orWhere('venue', 'like', "%{$q}%");
                });
            })
            ->orderByDesc('likes_count')
            ->limit(25)
            ->get()
            ->map(function ($e) {
                return [
                    'id' => $e->id,
                    'title' => $e->event_name,
                    'date' => $e->event_date,
                    'location' => $e->location,
                    'venue' => $e->venue,
                    'banner' => $e->event_image ? asset('storage/' . $e->event_image) : asset('default.png'),
                    'organizer' => $e->organizer?->business_name,
                    'price' => $e->regular_price,
                    'url' => route('event.show', $e->id),
                    'ticket_url' => route('payment.page', ['event' => $e->id, 'ticket_type' => 'regular', 'quantity' => 1]),
                    'likes' => (int) $e->likes_count,
                ];
            })
            ->values();

        return response()->json(['data' => $events]);
    }

    public function createConversation(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'recipient_id' => ['required', 'integer', Rule::exists('users', 'id')],
        ]);

        $recipient = User::findOrFail($validated['recipient_id']);

        if (! $this->canMessage($user, $recipient)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $conversation = DB::transaction(function () use ($user, $recipient) {
            $existing = Conversation::query()
                ->permanent()
                ->where('is_group', false)
                ->whereHas('participants', fn($q) => $q->where('user_id', $user->id))
                ->whereHas('participants', fn($q) => $q->where('user_id', $recipient->id))
                ->first();

            if ($existing) {
                $existing->participants()
                    ->whereIn('user_id', [$user->id, $recipient->id])
                    ->update([
                        'deleted_at' => null,
                        'cleared_at' => null,
                    ]);

                return $existing;
            }

            $conv = Conversation::create([
                'is_group' => false,
                'name' => null,
                'event_id' => null,
            ]);

            $conv->participants()->createMany([
                ['user_id' => $user->id, 'role' => 'member'],
                ['user_id' => $recipient->id, 'role' => 'member'],
            ]);

            return $conv;
        });

        $conversation->loadMissing([
            'event',
            'participants' => fn($query) => $query->whereNull('deleted_at'),
            'participants.user',
            'lastMessage.sender',
        ]);

        return response()->json([
            'success' => true,
            'conversation_id' => $conversation->id,
            'conversation' => $this->formatConversation($conversation, $user),
        ]);
    }

    public function conversationInfo(Request $request, Conversation $conversation)
    {
        \App\Models\Experience::where('expires_at', '<=', now())->delete();
        $user = $request->user();
        if (! $this->isParticipant($conversation, $user)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $conversation->loadMissing([
            'event',
            'participants.user:id,first_name,last_name,username,profile_pic,avatar',
        ]);

        $participants = $conversation->participants->map(function ($p) use ($user) {
            $u = $p->user;
            $avatarPath = $u?->profile_pic ?? $u?->avatar;
            $avatarUrl = $avatarPath ? asset('storage/' . ltrim($avatarPath, '/')) : asset('default.png');
            $organizer = $u?->organizer;

            $activeExps = $u ? $u->activeExperiences()->get() : collect();
            $totalCount = $activeExps->count();
            $unseenCount = 0;
            if ($totalCount > 0 && $user) {
                $seenIds = \App\Models\PostcardView::where('user_id', $user->id)
                    ->whereIn('postcard_id', $activeExps->pluck('id'))
                    ->pluck('postcard_id')
                    ->toArray();
                $unseenCount = $activeExps->whereNotIn('id', $seenIds)->count();
            }

            return [
                'id' => $u?->id,
                'name' => $u ? (trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->username ?? 'User')) : 'User',
                'first_name' => $u?->first_name,
                'last_name' => $u?->last_name,
                'username' => $u?->username,
                'email' => $u?->email,
                'bio' => $u?->bio,
                'avatar' => $avatarUrl,
                'has_experience' => $totalCount > 0,
                'experiences_count' => $totalCount,
                'unseen_experiences_count' => $unseenCount,
                'role' => $p->role,
                'profile_url' => $u ? route('user.profile', $u->id) : null,
                'joined' => $u?->created_at?->format('M d, Y'),
                'followers_count' => $u ? $u->followers()->count() : 0,
                'following_count' => $u ? $u->following()->count() : 0,
                'trends_count' => $u ? $u->trends()->count() : 0,
                'tickets_count' => $u ? $u->tickets()->count() : 0,
                'organizer' => $organizer ? [
                    'id' => $organizer->id,
                    'business_name' => $organizer->business_name,
                    'business_email' => $organizer->business_email,
                    'business_website' => $organizer->business_website,
                    'description' => $organizer->description,
                    'is_verified' => (bool) $organizer->is_verified,
                    'events_count' => $organizer->events()->count(),
                    'followers_count' => $organizer->followers()->count(),
                    'url' => route('organizer.details', $organizer->id),
                ] : null,
            ];
        })->values();

        $profileUser = $conversation->is_group
            ? null
            : $participants->first(fn($participant) => (int) $participant['id'] !== (int) $user->id);

        $event = $conversation->event ? [
            'id' => $conversation->event->id,
            'title' => $conversation->event->event_name,
            'date' => $conversation->event->event_date,
            'location' => $conversation->event->location,
            'venue' => $conversation->event->venue,
            'banner' => $conversation->event->event_image ? asset('storage/' . $conversation->event->event_image) : asset('default.png'),
            'url' => route('event.show', $conversation->event->id),
        ] : null;

        return response()->json([
            'data' => [
                'id' => $conversation->id,
                'is_group' => (bool) $conversation->is_group,
                'name' => $conversation->name,
                'event' => $event,
                'participants' => $participants,
                'profile_user' => $profileUser,
            ],
        ]);
    }

    public function messages(Request $request, Conversation $conversation)
    {
        \App\Models\Experience::where('expires_at', '<=', now())->delete();
        $user = $request->user();
        if (! $this->isParticipant($conversation, $user)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $participant = $conversation->participants()
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->first();

        if (! $participant) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $clearedAt = $participant->cleared_at;

        // Mark all messages from others as delivered for the current user
        $undelivered = $conversation->messages()
            ->where('sender_id', '!=', $user->id)
            ->whereDoesntHave('deliveries', fn($q) => $q->where('user_id', $user->id))
            ->get();

        if ($undelivered->isNotEmpty()) {
            $now = now();
            $rows = $undelivered->map(fn($m) => [
                'message_id' => $m->id,
                'user_id' => $user->id,
                'delivered_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();

            DB::table('message_deliveries')->insertOrIgnore($rows);

            foreach ($undelivered as $m) {
                try {
                    broadcast(new \App\Events\MessageDelivered($m->id, $conversation->id, $user->id))->toOthers();
                } catch (\Exception $e) {
                    // Ignore broadcast errors
                }
            }
        }

        $with = ['sender:id,first_name,last_name,username,profile_pic,avatar', 'attachments', 'event', 'replyTo.sender:id,first_name,last_name,username', 'reads.user:id,first_name,last_name,username', 'conversation.participants', 'deliveries'];
        if (Schema::hasTable('message_reactions')) {
            $with[] = 'reactions';
        }

        $messagesQuery = $conversation->messages();
        if ($clearedAt) {
            $messagesQuery->where('created_at', '>', $clearedAt);
        }

        $messages = $messagesQuery
            ->with($with)
            ->latest()
            ->paginate(25);

        $data = $messages->getCollection()->map(function (Message $m) use ($user) {
            return $this->formatMessage($m, $user);
        })->values();

        return response()->json([
            'data' => $data,
            'next_page_url' => $messages->nextPageUrl(),
        ]);
    }

    public function sendMessage(Request $request, Conversation $conversation)
    {
        $user = $request->user();
        if (! $this->isParticipant($conversation, $user)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'body' => ['nullable', 'string'],
            'type' => ['required', 'string', Rule::in(['text', 'image', 'video', 'voice', 'document', 'location', 'event_share', 'event_recommendation', 'attachment', 'system'])],
            'event_id' => ['nullable', Rule::exists('events', 'id')],
            'reply_to_id' => ['nullable', Rule::exists('messages', 'id')],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'files' => ['nullable', 'array'],
            'files.*' => ['file', 'max:51200'], // 50MB per file
        ]);

        if (in_array($validated['type'], ['event_recommendation', 'event_share'], true) && empty($validated['event_id'])) {
            return response()->json(['message' => 'event_id is required for event recommendation'], 422);
        }

        if (in_array($validated['type'], ['attachment', 'image', 'video', 'voice', 'document'], true) && ! $request->hasFile('files')) {
            return response()->json(['message' => 'files are required for attachment messages'], 422);
        }

        if ($validated['type'] === 'location' && (! isset($validated['latitude'], $validated['longitude']))) {
            return response()->json(['message' => 'latitude and longitude are required for location messages'], 422);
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
                    $mime = $file->getMimeType() ?: 'application/octet-stream';
                    $m->attachments()->create([
                        'path' => $path,
                        'type' => $mime,
                        'size' => $file->getSize(),
                    ]);
                }
            }

            return $m;
        });

        $message->load(['sender', 'attachments', 'event', 'replyTo.sender', 'reads.user:id,first_name,last_name,username', 'conversation.participants', 'deliveries']);
        if (Schema::hasTable('message_reactions')) {
            $message->load('reactions');
        }

        try {
            broadcast(new \App\Events\MessageSent($message))->toOthers();
        } catch (\Throwable $e) {
            // Realtime broadcast is best-effort; never fail a persisted message.
        }

        return response()->json([
            'success' => true,
            'message' => $this->formatMessage($message, $user),
        ]);
    }

    public function markRead(Request $request, Conversation $conversation)
    {
        $user = $request->user();
        if (! $this->isParticipant($conversation, $user)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $latestId = $conversation->messages()->max('id');
        if (! $latestId) {
            return response()->json(['success' => true]);
        }

        $unread = $conversation->messages()
            ->where('id', '<=', $latestId)
            ->where('sender_id', '!=', $user->id)
            ->whereDoesntHave('reads', fn($q) => $q->where('user_id', $user->id))
            ->pluck('id');

        if ($unread->isEmpty()) {
            return response()->json(['success' => true]);
        }

        $rows = $unread->map(fn($id) => [
            'message_id' => $id,
            'user_id' => $user->id,
            'read_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ])->all();

        foreach ($rows as $row) {
            DB::table('message_reads')->updateOrInsert(
                ['message_id' => $row['message_id'], 'user_id' => $row['user_id']],
                ['read_at' => $row['read_at'], 'updated_at' => $row['updated_at'], 'created_at' => $row['created_at']]
            );
        }

        try {
            broadcast(new \App\Events\MessageSeen($conversation->id, $user->id, $unread->toArray()))->toOthers();
        } catch (\Exception $e) {
            // Ignore broadcast errors
        }

        return response()->json(['success' => true]);
    }

    public function markDelivered(Request $request, Message $message)
    {
        $user = $request->user();

        if (!$message->conversation || !$this->isParticipant($message->conversation, $user)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        DB::table('message_deliveries')->updateOrInsert(
            ['message_id' => $message->id, 'user_id' => $user->id],
            ['delivered_at' => now(), 'created_at' => now(), 'updated_at' => now()]
        );

        try {
            broadcast(new \App\Events\MessageDelivered($message->id, $message->conversation_id, $user->id))->toOthers();
        } catch (\Exception $e) {
            // Ignore broadcast errors
        }

        return response()->json(['success' => true]);
    }

    public function updateConversationPreferences(Request $request, Conversation $conversation)
    {
        $user = $request->user();
        if (! $this->isParticipant($conversation, $user)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'muted' => ['nullable', 'boolean'],
            'archived' => ['nullable', 'boolean'],
            'pinned' => ['nullable', 'boolean'],
        ]);

        $updates = [];
        if (array_key_exists('muted', $validated)) {
            $updates['muted_until'] = $validated['muted'] ? now()->addYears(10) : null;
        }
        if (array_key_exists('archived', $validated)) {
            $updates['archived_at'] = $validated['archived'] ? now() : null;
        }
        if (array_key_exists('pinned', $validated)) {
            $updates['pinned_at'] = $validated['pinned'] ? now() : null;
        }

        $conversation->participants()->where('user_id', $user->id)->update($updates);

        return response()->json([
            'success' => true,
            'preferences' => [
                'muted' => array_key_exists('muted_until', $updates) ? (bool) $updates['muted_until'] : null,
                'archived' => array_key_exists('archived_at', $updates) ? (bool) $updates['archived_at'] : null,
                'pinned' => array_key_exists('pinned_at', $updates) ? (bool) $updates['pinned_at'] : null,
            ],
        ]);
    }

    public function broadcastToEvent(Request $request, Event $event)
    {
        $user = $request->user();
        if ((int) $event->organizer?->user_id !== (int) $user->id) {
            return response()->json(['message' => 'Only the organizer can broadcast to attendees.'], 403);
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ]);

        $conversation = $this->ensureEventConversation($event);

        $message = $conversation->messages()->create([
            'sender_id' => $user->id,
            'body' => $validated['body'],
            'type' => 'system',
        ]);

        $message->load(['sender', 'attachments', 'event', 'replyTo.sender', 'reads.user:id,first_name,last_name,username', 'conversation.participants']);
        try {
            broadcast(new \App\Events\MessageSent($message))->toOthers();
        } catch (\Throwable $e) {
            // Realtime broadcast is best-effort; never fail a persisted message.
        }

        return response()->json(['success' => true, 'message' => $this->formatMessage($message, $user)]);
    }

    public function blockUser(Request $request, User $user)
    {
        if ((int) $request->user()->id === (int) $user->id) {
            return response()->json(['message' => 'You cannot block yourself.'], 422);
        }

        DB::table('user_blocks')->updateOrInsert(
            ['blocker_id' => $request->user()->id, 'blocked_id' => $user->id],
            ['created_at' => now(), 'updated_at' => now()]
        );

        return response()->json(['success' => true, 'blocked' => true]);
    }

    public function unblockUser(Request $request, User $user)
    {
        DB::table('user_blocks')
            ->where('blocker_id', $request->user()->id)
            ->where('blocked_id', $user->id)
            ->delete();

        return response()->json(['success' => true, 'blocked' => false]);
    }

    public function reportUser(Request $request, User $user)
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:120'],
            'details' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::table('user_reports')->insert([
            'reporter_id' => $request->user()->id,
            'reported_user_id' => $user->id,
            'message_id' => null,
            'reason' => $validated['reason'] ?? null,
            'details' => $validated['details'] ?? null,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true]);
    }

    public function reportMessage(Request $request, Message $message)
    {
        $user = $request->user();
        $message->loadMissing('conversation.participants');
        if (! $message->conversation || ! $this->isParticipant($message->conversation, $user)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:120'],
            'details' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::table('user_reports')->insert([
            'reporter_id' => $user->id,
            'reported_user_id' => $message->sender_id,
            'message_id' => $message->id,
            'reason' => $validated['reason'] ?? null,
            'details' => $validated['details'] ?? null,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true]);
    }

    public function clearConversation(Request $request, Conversation $conversation)
    {
        $user = $request->user();
        if (! $this->isParticipant($conversation, $user)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $conversation->participants()
            ->where('user_id', $user->id)
            ->update(['cleared_at' => now()]);

        return response()->json(['success' => true]);
    }

    public function deleteConversation(Request $request, Conversation $conversation)
    {
        $user = $request->user();
        if (! $this->isParticipant($conversation, $user)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // Per-user soft delete: hide conversation for the current user only
        $conversation->participants()
            ->where('user_id', $user->id)
            ->update(['deleted_at' => now()]);

        return response()->json(['success' => true, 'deleted' => true]);
    }

    public function downloadAttachment(Request $request, MessageAttachment $attachment)
    {
        $user = $request->user();

        $attachment->loadMissing('message.conversation.participants');
        $conversation = $attachment->message?->conversation;

        if (! $conversation || ! $this->isParticipant($conversation, $user)) {
            abort(403);
        }

        if (! Storage::disk('local')->exists($attachment->path)) {
            abort(404);
        }

        $filename = basename($attachment->path);

        return Storage::disk('local')->download($attachment->path, $filename);
    }

    public function viewAttachment(Request $request, MessageAttachment $attachment)
    {
        $user = $request->user();

        $attachment->loadMissing('message.conversation.participants');
        $conversation = $attachment->message?->conversation;

        if (! $conversation || ! $this->isParticipant($conversation, $user)) {
            abort(403);
        }

        if (! Storage::disk('local')->exists($attachment->path)) {
            abort(404);
        }

        $absolute = realpath(Storage::disk('local')->path($attachment->path));
        $root = realpath(Storage::disk('local')->path(''));
        if (! $root || ! $absolute || ! is_file($absolute) || ! str_starts_with($absolute, $root.DIRECTORY_SEPARATOR)) {
            abort(404);
        }

        $name = $attachment->name ?: basename($attachment->path);
        return response()->file($absolute, [
            'Content-Type' => $attachment->type ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.addslashes($name).'"',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    public function toggleReaction(Request $request, Message $message)
    {
        $user = $request->user();
        $message->loadMissing('conversation.participants');

        if (! $message->conversation || ! $this->isParticipant($message->conversation, $user)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'emoji' => ['required', 'string', 'max:32'],
        ]);

        $exists = MessageReaction::query()
            ->where('message_id', $message->id)
            ->where('user_id', $user->id)
            ->where('emoji', $validated['emoji'])
            ->exists();

        if ($exists) {
            MessageReaction::query()
                ->where('message_id', $message->id)
                ->where('user_id', $user->id)
                ->where('emoji', $validated['emoji'])
                ->delete();
        } else {
            MessageReaction::create([
                'message_id' => $message->id,
                'user_id' => $user->id,
                'emoji' => $validated['emoji'],
            ]);
        }

        $message->loadMissing('reactions.user:id,first_name,last_name,username');

        $grouped = $message->reactions->groupBy('emoji')->map(function ($items, $emoji) use ($user) {
            return [
                'emoji' => $emoji,
                'count' => $items->count(),
                'reacted' => $items->contains(fn($reaction) => (int) $reaction->user_id === (int) $user->id),
            ];
        })->values();

        return response()->json([
            'success' => true,
            'reactions' => $grouped,
        ]);
    }

    public function joinGroup(Request $request, Event $event)
    {
        // Must be a paid ticket holder
        $isBuyer = \App\Models\TicketPurchase::where('event_id', $event->id)
            ->where('user_id', auth()->id())
            ->where('status', 'paid')
            ->exists();

        if (!$isBuyer && $event->organizer_id !== auth()->user()->organizer?->id) {
            return redirect()->back()->withErrors(['message' => 'You must be a ticket holder to join the event group.']);
        }

        $conversation = $this->ensureEventConversation($event);

        $conversation->participants()->updateOrCreate([
            'user_id' => auth()->id(),
        ], [
            'deleted_at' => null,
            'cleared_at' => null,
            'role' => 'member',
        ]);

        return redirect()->route('user.dashboard.messages')->with('success', 'Joined group chat successfully!');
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

    private function ensureEventConversation(Event $event): Conversation
    {
        $conversation = Conversation::firstOrCreate([
            'is_group' => true,
            'event_id' => $event->id,
            'match_id' => null,
        ], [
            'name' => $event->event_name . ' Group',
        ]);

        if ($event->organizer?->user_id) {
            $conversation->participants()->updateOrCreate([
                'user_id' => $event->organizer->user_id,
            ], [
                'deleted_at' => null,
                'role' => 'admin',
            ]);
        }

        return $conversation;
    }

    private function formatConversation(Conversation $conversation, User $viewer): array
    {
        $participant = $conversation->participants->firstWhere('user_id', $viewer->id);
        $otherUser = $conversation->is_group
            ? null
            : $conversation->participants->where('user_id', '!=', $viewer->id)->first()?->user;

        $name = $conversation->is_group
            ? $conversation->name
            : ($otherUser ? trim(($otherUser->first_name ?? '') . ' ' . ($otherUser->last_name ?? '')) : 'Unknown');

        $avatarPath = $conversation->is_group ? $conversation->event?->event_image : null;
        $avatar = $conversation->is_group
            ? ($avatarPath ? asset('storage/' . ltrim($avatarPath, '/')) : asset('default.png'))
            : ($otherUser?->profile_photo_url ?? asset('default.png'));

        $activeExps = $otherUser ? $otherUser->activeExperiences()->get() : collect();
        $totalCount = $activeExps->count();
        $unseenCount = 0;
        if ($totalCount > 0) {
            $seenIds = \App\Models\PostcardView::where('user_id', $viewer->id)
                ->whereIn('postcard_id', $activeExps->pluck('id'))
                ->pluck('postcard_id')
                ->toArray();
            $unseenCount = $activeExps->whereNotIn('id', $seenIds)->count();
        }

        return [
            'id' => $conversation->id,
            'name' => $name ?: 'Unknown',
            'avatar' => $avatar,
            'is_group' => (bool) $conversation->is_group,
            'other_user_id' => $otherUser?->id,
            'has_experience' => $totalCount > 0,
            'experiences_count' => $totalCount,
            'unseen_experiences_count' => $unseenCount,
            'archived' => (bool) $participant?->archived_at,
            'pinned' => (bool) $participant?->pinned_at,
            'muted' => (bool) $participant?->muted_until,
            'unread_count' => (int) ($conversation->unread_messages_count ?? 0),
            'last_message' => $conversation->lastMessage ? [
                'body' => $conversation->lastMessage->type === 'text'
                    ? $conversation->lastMessage->body
                    : '[' . ucfirst($conversation->lastMessage->type) . ']',
                'is_mine' => (int) $conversation->lastMessage->sender_id === (int) $viewer->id,
                'time' => $conversation->lastMessage->created_at?->shortAbsoluteDiffForHumans(),
            ] : null,
        ];
    }

    private function formatMessage(Message $m, User $viewer): array
    {
        $sender = $m->sender;
        $avatarPath = $sender?->profile_pic ?? $sender?->avatar;
        $avatarUrl = $avatarPath ? asset('storage/' . ltrim($avatarPath, '/')) : asset('default.png');

        $readBy = $m->relationLoaded('reads')
            ? $m->reads->map(fn($read) => [
                'user_id' => $read->user_id,
                'name' => trim(($read->user?->first_name ?? '') . ' ' . ($read->user?->last_name ?? '')) ?: ($read->user?->username ?? 'User'),
                'read_at' => $read->read_at?->toIso8601String(),
            ])->values()
            : collect();

        $location = null;
        if ($m->type === 'location' && $m->body) {
            $decoded = json_decode($m->body, true);
            if (is_array($decoded) && isset($decoded['latitude'], $decoded['longitude'])) {
                $location = [
                    'latitude' => $decoded['latitude'],
                    'longitude' => $decoded['longitude'],
                    'label' => $decoded['label'] ?? null,
                    'url' => 'https://www.google.com/maps?q=' . $decoded['latitude'] . ',' . $decoded['longitude'],
                ];
            }
        }

        $isMine = (int) $m->sender_id === (int) $viewer->id;
        $deliveryStatus = 'sent';
        
        if ($isMine) {
            $delivered = false;
            if ($m->relationLoaded('deliveries')) {
                $delivered = $m->deliveries->where('user_id', '!=', $viewer->id)->isNotEmpty();
            } else {
                $delivered = $m->deliveries()->where('user_id', '!=', $viewer->id)->exists();
            }

            // Check if anyone has read the message (excluding current user)
            $readByOthers = $readBy->filter(fn($r) => (int) $r['user_id'] !== (int) $viewer->id);

            if ($readByOthers->isNotEmpty()) {
                $deliveryStatus = 'seen';
            } elseif ($delivered) {
                $deliveryStatus = 'delivered';
            }
        }
        return [
            'id' => $m->id,
            'conversation_id' => $m->conversation_id,
            'sender_id' => $m->sender_id,
            'sender' => $sender ? [
                'id' => $sender->id,
                'name' => trim(($sender->first_name ?? '') . ' ' . ($sender->last_name ?? '')) ?: ($sender->username ?? 'User'),
                'username' => $sender->username,
                'avatar' => $avatarUrl,
            ] : null,
            'body' => $m->type === 'location' ? ($location['label'] ?? 'Shared location') : $m->body,
            'type' => $m->type,
            'location' => $location,
            'event' => $m->event ? [
                'id' => $m->event->id,
                'title' => $m->event->event_name,
                'date' => $m->event->event_date,
                'location' => $m->event->location,
                'venue' => $m->event->venue,
                'banner' => $m->event->event_image ? asset('storage/' . $m->event->event_image) : asset('default.png'),
                'price' => $m->event->regular_price,
                'url' => route('event.show', $m->event->id),
                'ticket_url' => route('payment.page', ['event' => $m->event->id, 'ticket_type' => 'regular', 'quantity' => 1]),
            ] : null,
            'attachments' => $m->attachments?->map(function ($a) use ($m) {
                $mime = strtolower((string) ($a->type ?? ''));
                $kind = match (true) {
                    $m->type === 'voice' || $m->type === 'audio' => 'voice',
                    $m->type === 'image' || str_starts_with($mime, 'image/') => 'image',
                    $m->type === 'video' || str_starts_with($mime, 'video/') => 'video',
                    str_starts_with($mime, 'audio/') => 'voice',
                    default => 'document',
                };
                return [
                    'id' => $a->id,
                    'name' => $a->name ?: basename((string) $a->path),
                    'type' => $a->type,
                    'kind' => $kind,
                    'size' => $a->size,
                    'duration' => $a->duration_seconds !== null ? (int) $a->duration_seconds : null,
                    'waveform' => is_array($a->waveform) ? array_values($a->waveform) : null,
                    'url' => route('messages.attachments.download', $a->id),
                    'view_url' => route('messages.attachments.view', $a->id),
                ];
            })->all() ?? [],
            'reactions' => $m->relationLoaded('reactions')
                ? $m->reactions->groupBy('emoji')->map(fn($items, $emoji) => [
                    'emoji' => $emoji,
                    'count' => $items->count(),
                    'reacted' => $items->contains(fn($reaction) => (int) $reaction->user_id === (int) $viewer->id),
                ])->values()
                : [],
            'reply_to' => $m->replyTo ? [
                'id' => $m->replyTo->id,
                'sender_name' => trim(($m->replyTo->sender?->first_name ?? '') . ' ' . ($m->replyTo->sender?->last_name ?? '')) ?: ($m->replyTo->sender?->username ?? 'User'),
                'body' => $m->replyTo->body,
                'type' => $m->replyTo->type,
            ] : null,
            'created_at' => $m->created_at?->toIso8601String(),
            'time' => $m->created_at?->shortAbsoluteDiffForHumans(),
            'is_mine' => $isMine,
            'read_by' => $readBy,
            'read_count' => $readBy->count(),
            'delivery_status' => $isMine ? $deliveryStatus : null,
        ];
    }
}
