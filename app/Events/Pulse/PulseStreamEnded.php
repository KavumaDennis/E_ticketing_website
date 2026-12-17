<?php

namespace App\Events\Pulse;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PulseStreamEnded implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $eventId,
        public int $streamId,
        public string $streamUuid,
        public string $reason,
        public int $activeStreamCount,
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
        return 'pulse.stream.ended';
    }

    public function broadcastWith(): array
    {
        return [
            'event_id' => $this->eventId,
            'stream_id' => $this->streamId,
            'stream_uuid' => $this->streamUuid,
            'reason' => $this->reason,
            'active_stream_count' => $this->activeStreamCount,
        ];
    }
}
