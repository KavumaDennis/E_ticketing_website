<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\UserResource;
use App\Models\ChatCall;
use App\Models\Conversation;
use App\Models\User;
use App\Services\ChatCallService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class ChatCallController extends ApiController
{
    public function __construct(
        private readonly ChatCallService $calls
    ) {
    }

    /**
     * POST /api/v1/conversations/{conversation}/calls
     */
    public function initiate(Request $request, Conversation $conversation): JsonResponse
    {
        $user = $request->user();
        $this->assertParticipant($conversation, $user);

        $validated = $request->validate([
            'call_type' => 'required|in:voice,video',
        ]);

        try {
            $result = $this->calls->initiate($conversation, $user, $validated['call_type']);
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), [], 422);
        }

        return $this->ok('Call initiated.', [
            'call' => $this->serializeCall($result['call']),
            'credentials' => $result['credentials'],
            'realtime' => $this->realtimeConfig(),
        ], 201);
    }

    /**
     * GET /api/v1/calls/incoming
     * Finds ringing 1:1 calls AND ringing group calls in conversations the user participates in.
     */
    public function incoming(Request $request): JsonResponse
    {
        $user = $request->user();

        $call = ChatCall::where('status', ChatCall::STATUS_RINGING)
            ->where('caller_id', '!=', $user->id)
            ->where('created_at', '>=', now()->subSeconds(ChatCallService::RING_TIMEOUT_SECONDS))
            ->where(function ($q) use ($user) {
                $q->where('callee_id', $user->id)
                    ->orWhere(function ($groupQ) use ($user) {
                        $groupQ->whereNull('callee_id')
                            ->whereHas('conversation.participants', function ($p) use ($user) {
                                $p->where('user_id', $user->id)
                                    ->whereNull('deleted_at')
                                    ->whereNull('banned_at');
                            });
                    });
            })
            ->with(['caller', 'callee'])
            ->latest('id')
            ->first();

        return $this->ok('Incoming call check complete.', [
            'call' => $call ? $this->serializeCall($call) : null,
            'realtime' => $this->realtimeConfig(),
        ]);
    }

    /**
     * GET /api/v1/calls/{call}
     */
    public function show(Request $request, ChatCall $call): JsonResponse
    {
        $this->assertParticipant($call->conversation, $request->user());
        $call->load(['caller', 'callee']);

        return $this->ok('Call state retrieved.', [
            'call' => $this->serializeCall($call),
        ]);
    }

    /**
     * POST /api/v1/calls/{call}/accept
     */
    public function accept(Request $request, ChatCall $call): JsonResponse
    {
        $this->assertParticipant($call->conversation, $request->user());

        try {
            $result = $this->calls->accept($call, $request->user());
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), [], 422);
        }

        return $this->ok('Call accepted.', [
            'call' => $this->serializeCall($result['call']),
            'credentials' => $result['credentials'],
        ]);
    }

    /**
     * POST /api/v1/calls/{call}/decline
     */
    public function decline(Request $request, ChatCall $call): JsonResponse
    {
        $this->assertParticipant($call->conversation, $request->user());
        $updated = $this->calls->decline($call, $request->user());

        return $this->ok('Call declined.', [
            'call' => $this->serializeCall($updated),
        ]);
    }

    /**
     * POST /api/v1/calls/{call}/invite
     */
    public function invite(Request $request, ChatCall $call): JsonResponse
    {
        $this->assertParticipant($call->conversation, $request->user());

        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
        ]);

        $invitee = User::findOrFail((int) $validated['user_id']);

        try {
            $updated = $this->calls->invite($call, $request->user(), $invitee);
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), [], 422);
        }

        return $this->ok('Call invite sent.', [
            'call' => $this->serializeCall($updated),
        ]);
    }

    /**
     * POST /api/v1/calls/{call}/end
     */
    public function end(Request $request, ChatCall $call): JsonResponse
    {
        $this->assertParticipant($call->conversation, $request->user());
        $updated = $this->calls->end($call, $request->user());

        return $this->ok('Call ended.', [
            'call' => $this->serializeCall($updated),
        ]);
    }

    private function assertParticipant(Conversation $conversation, User $user): void
    {
        $isMember = $conversation->participants()
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->whereNull('banned_at')
            ->exists();

        $this->abortUnless($isMember, 'You are not a participant in this conversation.');
    }

    private function serializeCall(ChatCall $call): array
    {
        return [
            'id' => (int) $call->id,
            'uuid' => $call->uuid,
            'conversation_id' => (int) $call->conversation_id,
            'call_type' => $call->call_type,
            'status' => $call->status,
            'room_name' => $call->room_name,
            'caller_id' => (int) $call->caller_id,
            'callee_id' => $call->callee_id ? (int) $call->callee_id : null,
            'caller' => UserResource::public($call->caller),
            'callee' => UserResource::public($call->callee),
            'duration_seconds' => (int) $call->duration_seconds,
            'started_at' => optional($call->started_at)->toIso8601String(),
            'answered_at' => optional($call->answered_at)->toIso8601String(),
            'ended_at' => optional($call->ended_at)->toIso8601String(),
        ];
    }

    private function realtimeConfig(): array
    {
        $driver = (string) config('broadcasting.default', 'null');
        $reverb = config('broadcasting.connections.reverb', []);
        $opts = is_array($reverb['options'] ?? null) ? $reverb['options'] : [];

        return [
            'driver' => $driver,
            'key' => (string) ($reverb['key'] ?? ''),
            'host' => (string) ($opts['host'] ?? 'localhost'),
            'port' => (int) ($opts['port'] ?? 8080),
            'scheme' => (string) ($opts['scheme'] ?? 'http'),
        ];
    }
}
