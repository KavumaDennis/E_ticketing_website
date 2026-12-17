<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class DeleteExpiredEvents extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'events:delete-expired {--force : Explicitly confirm deletion of unreferenced expired events}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Prune expired events only when explicitly forced and with zero ticket, attendance, or memory records';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        if (! $this->option('force')) {
            $this->warn('Refusing to hard-delete expired events without --force. Past events are retained for order history, organizer payouts, memories, and communities.');

            return self::SUCCESS;
        }

        $events = \App\Models\Event::whereDate('event_date', '<=', now()->subDays(5))
            ->doesntHave('ticketPurchases')
            ->doesntHave('tickets')
            ->get();

        $deleted = 0;

        foreach ($events as $event) {
            if (\App\Models\TicketCheckIn::where('event_id', $event->id)->exists()
                || \App\Models\Memory::where('event_id', $event->id)->exists()) {
                continue;
            }

            if ($event->event_image && \Illuminate\Support\Facades\Storage::disk('public')->exists($event->event_image)) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($event->event_image);
            }
            $event->delete();
            $deleted++;
        }

        $this->info("Deleted {$deleted} unreferenced expired events.");

        return self::SUCCESS;
    }
}
