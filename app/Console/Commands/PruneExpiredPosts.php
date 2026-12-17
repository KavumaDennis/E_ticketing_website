<?php

namespace App\Console\Commands;

use App\Models\Postcard;
use App\Models\PostcardRepost;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Defense-in-depth cleanup for expired social content.
 *
 * Expired postcards are already invisible because every active feed query
 * filters on expires_at — this command only reclaims storage. Media referenced
 * by a durable Memory is preserved.
 */
class PruneExpiredPosts extends Command
{
    protected $signature = 'posts:prune-expired';

    protected $description = 'Prune expired postcards and reposts (already hidden from feeds by query filters).';

    public function handle(): int
    {
        $protectedIds = [];
        $protectedPaths = [];
        if (Schema::hasTable('memory_media')) {
            $protectedIds = DB::table('memory_media')
                ->whereNotNull('postcard_media_id')
                ->pluck('postcard_media_id')
                ->all();
            $protectedPaths = DB::table('memory_media')
                ->pluck('path')
                ->all();
        }

        $postcards = Postcard::whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->get();

        $count = 0;
        foreach ($postcards as $postcard) {
            foreach ($postcard->media as $media) {
                // Still displayed by a durable Memory: keep both the row and
                // the file so the memory survives postcard expiry.
                if (in_array($media->id, $protectedIds, true) || in_array($media->path, $protectedPaths, true)) {
                    continue;
                }

                Storage::disk('public')->delete($media->path);
                $media->delete();
            }

            $postcard->delete();
            $count++;
        }

        $reposts = PostcardRepost::where('expires_at', '<=', now())->delete();

        $this->info("Pruned {$count} expired postcards and {$reposts} expired reposts.");

        return self::SUCCESS;
    }
}
