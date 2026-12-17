<?php

namespace App\Events\Pulse;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PulseStreamCommentPosted implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $streamId,
        public int $eventId,
        public array $comment,
    ) {
    }

    public function broadcastOn(): array
    {
        return [new Channel("pulse.stream.{$this->streamId}")];
    }

    public function broadcastAs(): string
    {
        return 'pulse.stream.comment';
    }

    public function broadcastWith(): array
    {
        return [
            'stream_id' => $this->streamId,
            'event_id' => $this->eventId,
            'comment' => $this->comment,
        ];
    }
}
