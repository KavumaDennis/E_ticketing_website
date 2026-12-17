<?php

namespace App\Console\Commands;

use App\Models\MessageAttachment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Removes message attachment files no row points at (a crashed request between store()
 * and commit). Files younger than a day are skipped so an in-flight send is never raced.
 */
class PruneOrphanMessageAttachments extends Command
{
    protected $signature = 'messages:prune-orphan-attachments {--dry-run}';

    protected $description = 'Delete message attachment files that no message_attachments row references';

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $cutoff = now()->subDay()->getTimestamp();
        $removed = 0;

        $known = MessageAttachment::query()->pluck('path')->flip();

        foreach ($disk->files('private/message_attachments') as $path) {
            if ($known->has($path) || $disk->lastModified($path) > $cutoff) {
                continue;
            }

            if (! $this->option('dry-run')) {
                $disk->delete($path);
            }
            $removed++;
        }

        $this->info(($this->option('dry-run') ? 'Would remove' : 'Removed')." {$removed} orphaned attachment file(s).");

        return self::SUCCESS;
    }
}
