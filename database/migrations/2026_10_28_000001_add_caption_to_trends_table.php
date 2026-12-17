<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 (step 1 of 2): introduce `caption` on trends and backfill it from the
 * legacy `title` + `body` columns without losing content.
 *
 * Deterministic merge rules (documented, no fabrication):
 *   - body empty            -> caption = title
 *   - title empty           -> caption = body
 *   - title === body        -> caption = body
 *   - body starts w/ title  -> caption = body
 *   - otherwise             -> caption = "{title}\n\n{body}"
 *
 * title + body are dropped only in the following migration, after this
 * backfill has run, so the data remains recoverable at every step.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('trends', 'caption')) {
            Schema::table('trends', function (Blueprint $table) {
                $table->text('caption')->nullable()->after('event_id');
            });
        }

        DB::table('trends')->orderBy('id')->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                $title = trim((string) ($row->title ?? ''));
                $body = trim((string) ($row->body ?? ''));

                if ($body === '') {
                    $caption = $title;
                } elseif ($title === '' || $title === $body) {
                    $caption = $body;
                } elseif (str_starts_with($body, $title)) {
                    $caption = $body;
                } else {
                    $caption = $title."\n\n".$body;
                }

                DB::table('trends')->where('id', $row->id)->update(['caption' => $caption]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('trends', function (Blueprint $table) {
            $table->dropColumn('caption');
        });
    }
};
