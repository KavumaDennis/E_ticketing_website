<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Services\MatchConversationService;
use Illuminate\Console\Command;

/**
 * Closes Event Matching for events that have finished: discovery stops, unconfirmed
 * temporary chats are destroyed, location sharing stops, and conversations already
 * transferred into ordinary messaging are left untouched.
 */
class ExpireEventMatching extends Command
{
    protected $signature = 'matching:expire {--event= : Expire a single event id}';

    protected $description = 'Expire Event Matching for events that have ended';

    public function handle(MatchConversationService $matches): int
    {
        $query = Event::query();

        if ($id = $this->option('event')) {
            $query->whereKey((int) $id);
        } else {
            // Only events whose matching window has actually closed.
            $query->where(function ($q) {
                $q->whereDate('event_date', '<', now()->toDateString())
                    ->orWhere(function ($inner) {
                        $inner->whereDate('event_date', now()->toDateString())
                            ->whereNotNull('end_time')
                            ->where('end_time', '<', now()->format('H:i:s'));
                    });
            });
        }

        $events = $query->get()->filter(fn (Event $event) => ! $event->matchingIsActive());

        if ($events->isEmpty()) {
            $this->info('No finished events to expire.');

            return self::SUCCESS;
        }

        foreach ($events as $event) {
            $counts = $matches->expireEvent($event);
            $this->line(sprintf(
                '%s (#%d): %d profiles expired, %d matches expired, %d temporary chats removed, %d groups closed.',
                $event->event_name,
                $event->id,
                $counts['availabilities'],
                $counts['matches_expired'],
                $counts['conversations_removed'],
                $counts['groups']
            ));
        }

        return self::SUCCESS;
    }
}