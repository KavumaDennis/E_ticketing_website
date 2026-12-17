<?php

namespace App\Observers;

use App\Models\Event;
use App\Models\EventCommunity;
use App\Services\EventCommunityService;

class EventObserver
{
    /**
     * Every event gets a community up front. It starts empty: the organiser is
     * seeded as an admin, and buyers only join when they choose to.
     */
    public function created(Event $event): void
    {
        if (EventCommunity::where('event_id', $event->id)->exists()) {
            return;
        }

        EventCommunityService::ensureForEvent($event);
    }
}
