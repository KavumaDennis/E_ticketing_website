<?php

namespace App\Events\Pulse;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PulseMomentUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $eventId,
        public int $momentId,
        public int $likesCount,
        public int $reactionsCount,
        public int $commentsCount,
    ) {
    }

    public function broadcastOn(): array
    {
        return [new Channel("pulse.event.{$this->eventId}")];
    }

    public function broadcastAs(): string
    {
        return 'pulse.moment.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'event_id' => $this->eventId,
            'moment_id' => $this->momentId,
            'likes_count' => $this->likesCount,
            'reactions_count' => $this->reactionsCount,
            'comments_count' => $this->commentsCount,
        ];
    }
}
