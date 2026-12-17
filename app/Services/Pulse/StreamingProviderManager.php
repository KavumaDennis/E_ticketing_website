<?php

namespace App\Services\Pulse;

use App\Contracts\Pulse\StreamingProviderInterface;

class StreamingProviderManager
{
    public function __construct(private readonly LiveKitStreamingProvider $livekit)
    {
    }

    public function provider(?string $driver = null): StreamingProviderInterface
    {
        $selected = $driver ?: (string) config('pulse.driver', 'livekit');

        return match ($selected) {
            'livekit' => $this->livekit,
            default => $this->livekit,
        };
    }
}
