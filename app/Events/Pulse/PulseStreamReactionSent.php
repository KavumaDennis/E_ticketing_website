<?php

namespace App\Events\Pulse;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PulseStreamReactionSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $streamId,
        public int $eventId,
        public string $emoji,
        public int $userId,
        public string $userLabel,
        public int $reactionsCount,
    ) {
    }

    public function broadcastOn(): array
    {
        return [new Channel("pulse.stream.{$this->streamId}")];
    }

    public function broadcastAs(): string
    {
        return 'pulse.stream.reaction';
    }

    public function broadcastWith(): array
    {
        return [
            'stream_id' => $this->streamId,
            'event_id' => $this->eventId,
            'emoji' => $this->emoji,
            'user_id' => $this->userId,
            'user_label' => $this->userLabel,
            'reactions_count' => $this->reactionsCount,
        ];
    }
}
