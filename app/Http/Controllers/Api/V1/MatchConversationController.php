<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\EventMatch;
use App\Services\MatchConversationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Match Chats and My Matches.
 *
 * The message bodies themselves are served by the existing MessageController against
 * the conversation id returned here, so attachments, voice notes, replies, delivery
 * and read receipts are the same code path as ordinary messaging. What differs is
 * the inbox: temporary match threads never appear in GET /conversations.
 */
class MatchConversationController extends ApiController
{
    public function __construct(private readonly MatchConversationService $matches)
    {
    }

    /** GET /api/v1/match/matches — every match the viewer is part of. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $eventId = $request->integer('event_id') ?: null;

        $rows = EventMatch::query()
            ->when($eventId, fn ($q) => $q->where('event_id', $eventId))
            ->where(function ($q) use ($user) {
                $q->where('requester_id', $user->id)
                    ->orWhere('recipient_id', $user->id)
                    ->orWhereHas('group.members', fn ($m) => $m->where('user_id', $user->id)->where('status', 'accepted'));
            })
            ->with(['event', 'requester', 'recipient', 'group', 'confirmations'])
            ->latest()
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($rows, 'Matches retrieved.', [
            'matches' => collect($rows->items())
                ->map(fn (EventMatch $match) => $this->matches->payload($match, $user))
                ->values(),
        ]);
    }

    /**
     * GET /api/v1/match/conversations — the Match Chats inbox.
     *
     * Only threads still linked to a live match are listed. Once a match is
     * confirmed the thread moves to the ordinary Messages inbox and disappears here.
     */
    public function conversations(Request $request): JsonResponse
    {
        $user = $request->user();

        $rows = EventMatch::query()
            ->open()
            ->whereNotNull('conversation_id')
            ->where(function ($q) use ($user) {
                $q->where('requester_id', $user->id)
                    ->orWhere('recipient_id', $user->id)
                    ->orWhereHas('group.members', fn ($m) => $m->where('user_id', $user->id)->where('status', 'accepted'));
            })
            ->with(['event', 'requester', 'recipient', 'group', 'conversation.lastMessage.sender', 'conversation.participants.user'])
            ->latest()
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        $items = collect($rows->items())->map(function (EventMatch $match) use ($user) {
            $conversation = $match->conversation;
            $payload = $this->matches->payload($match, $user);

            $payload['conversation'] = $conversation ? [
                'id' => (int) $conversation->id,
                'is_group' => (bool) $conversation->is_group,
                'name' => $conversation->name,
                'last_message' => $conversation->lastMessage ? [
                    'id' => (int) $conversation->lastMessage->id,
                    'body' => $conversation->lastMessage->body,
                    'type' => $conversation->lastMessage->type,
                    'sender_id' => (int) $conversation->lastMessage->sender_id,
                    'created_at' => optional($conversation->lastMessage->created_at)->toIso8601String(),
                ] : null,
                'unread_count' => $conversation->messages()
                    ->where('sender_id', '!=', $user->id)
                    ->whereDoesntHave('reads', fn ($read) => $read->where('user_id', $user->id))
                    ->count(),
            ] : null;

            return $payload;
        })->values();

        return $this->paged($rows, 'Match chats retrieved.', ['conversations' => $items]);
    }

    /** GET /api/v1/match/matches/{match} */
    public function show(Request $request, EventMatch $match): JsonResponse
    {
        $user = $request->user();
        $this->matches->requireParticipant($match, $user);

        return $this->ok('Match retrieved.', ['match' => $this->matches->payload($match, $user)]);
    }

    /** POST /api/v1/match/matches/{match}/confirm */
    public function confirm(Request $request, EventMatch $match): JsonResponse
    {
        $result = $this->matches->confirm($match, $request->user());

        return $this->ok(
            $result['confirmed']
                ? 'Match confirmed. The conversation is now in your Messages.'
                : 'Confirmation recorded. Waiting for the other side.',
            [
                'match' => $this->matches->payload($result['match'], $request->user()),
                'confirmed' => $result['confirmed'],
                'conversation_id' => $result['conversation_id'] ?? null,
                'waiting_for' => $result['waiting_for'] ?? [],
            ]
        );
    }

    /** POST /api/v1/match/matches/{match}/end */
    public function end(Request $request, EventMatch $match): JsonResponse
    {
        $match = $this->matches->end($match, $request->user());

        return $this->ok('Match ended.', [
            'match' => $this->matches->payload($match, $request->user()),
        ]);
    }

    /** PUT /api/v1/match/matches/{match}/meeting-point */
    public function meetingPoint(Request $request, EventMatch $match): JsonResponse
    {
        $user = $request->user();
        $this->matches->requireParticipant($match, $user);

        if (! $match->isOpen()) {
            return $this->deny('This match has ended or expired.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:120',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
        ]);

        $match->fill([
            'meeting_point_name' => $validated['name'],
            'meeting_point_latitude' => $validated['latitude'] ?? null,
            'meeting_point_longitude' => $validated['longitude'] ?? null,
        ])->save();

        return $this->ok('Meeting point saved.', [
            'match' => $this->matches->payload($match->fresh(), $user),
        ]);
    }

    private function deny(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [],
        ], 422);
    }
}