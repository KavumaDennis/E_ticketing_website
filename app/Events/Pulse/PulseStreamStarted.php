<?php

namespace App\Events\Pulse;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PulseStreamStarted implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $eventId,
        public array $stream,
        public int $activeStreamCount,
    ) {
    }

    public function broadcastOn(): array
    {
        return [new Channel("pulse.event.{$this->eventId}")];
    }

    public function broadcastAs(): string
    {
        return 'pulse.stream.started';
    }

    public function broadcastWith(): array
    {
        return [
            'event_id' => $this->eventId,
            'stream' => $this->stream,
            'active_stream_count' => $this->activeStreamCount,
        ];
    }
}
