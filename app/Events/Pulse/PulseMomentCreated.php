<?php

namespace App\Events\Pulse;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PulseMomentCreated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $eventId,
        public array $moment,
        public int $momentsCount,
    ) {
    }

    public function broadcastOn(): array
    {
        return [new Channel("pulse.event.{$this->eventId}")];
    }

    public function broadcastAs(): string
    {
        return 'pulse.moment.created';
    }

    public function broadcastWith(): array
    {
        return [
            'event_id' => $this->eventId,
            'moment' => $this->moment,
            'moments_count' => $this->momentsCount,
        ];
    }
}
