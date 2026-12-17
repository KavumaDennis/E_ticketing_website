<?php

namespace App\Events\Pulse;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PulseStreamUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $eventId,
        public int $streamId,
        public string $streamUuid,
        public string $status,
        public int $viewerCount,
    ) {
    }

    public function broadcastOn(): array
    {
        return [
            new Channel("pulse.event.{$this->eventId}"),
            new Channel("pulse.stream.{$this->streamId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'pulse.stream.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'event_id' => $this->eventId,
            'stream_id' => $this->streamId,
            'stream_uuid' => $this->streamUuid,
            'status' => $this->status,
            'viewer_count' => $this->viewerCount,
        ];
    }
}
