<?php

namespace App\Events;

use App\Http\Resources\UserResource;
use App\Models\ChatCall;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ChatCallSignal implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  int[]  $targetUserIds  Explicit user channels to notify (e.g. group participants or invited friends).
     */
    public function __construct(
        public readonly ChatCall $call,
        public readonly string $action,
        public readonly array $targetUserIds = [],
    ) {
        $this->call->loadMissing(['caller', 'callee']);
    }

    /**
     * Broadcast to the conversation channel and every participating user's call channel.
     *
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        $channels = [
            new Channel('calls.conversation.'.$this->call->conversation_id),
        ];

        $userIds = [(int) $this->call->caller_id];
        if ($this->call->callee_id) {
            $userIds[] = (int) $this->call->callee_id;
        }
        foreach ($this->targetUserIds as $uid) {
            $userIds[] = (int) $uid;
        }

        foreach (array_values(array_unique(array_filter($userIds))) as $uid) {
            $channels[] = new Channel('calls.user.'.$uid);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'chat.call.signal';
    }

    public function broadcastWith(): array
    {
        return [
            'action' => $this->action,
            'call' => [
                'id' => (int) $this->call->id,
                'uuid' => $this->call->uuid,
                'conversation_id' => (int) $this->call->conversation_id,
                'call_type' => $this->call->call_type,
                'status' => $this->call->status,
                'room_name' => $this->call->room_name,
                'caller_id' => (int) $this->call->caller_id,
                'callee_id' => $this->call->callee_id ? (int) $this->call->callee_id : null,
                'caller' => UserResource::public($this->call->caller),
                'callee' => UserResource::public($this->call->callee),
                'duration_seconds' => (int) $this->call->duration_seconds,
                'started_at' => optional($this->call->started_at)->toIso8601String(),
                'answered_at' => optional($this->call->answered_at)->toIso8601String(),
                'ended_at' => optional($this->call->ended_at)->toIso8601String(),
            ],
        ];
    }
}
