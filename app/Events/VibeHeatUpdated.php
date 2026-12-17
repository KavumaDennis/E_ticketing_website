<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class VibeHeatUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly array $hotspot
    ) {
    }

    public function broadcastOn(): array
    {
        return [new Channel('vibe.map.global')];
    }

    public function broadcastAs(): string
    {
        return 'vibe.heat.updated';
    }

    public function broadcastWith(): array
    {
        return ['hotspot' => $this->hotspot];
    }
}
