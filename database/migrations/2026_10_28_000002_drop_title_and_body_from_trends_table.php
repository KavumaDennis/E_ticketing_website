<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 (step 2 of 2): make `caption` canonical and remove the obsolete
 * `title` + `body` columns.
 *
 * down() re-adds the legacy columns and restores content from caption so a
 * rollback never loses user data (title = first 255 chars, body = full caption).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('trends', 'caption')) {
            DB::table('trends')->whereNull('caption')->update(['caption' => '']);
            Schema::table('trends', function (Blueprint $table) {
                $table->text('caption')->nullable(false)->change();
            });
        }

        Schema::table('trends', function (Blueprint $table) {
            if (Schema::hasColumn('trends', 'title')) {
                $table->dropColumn('title');
            }
            if (Schema::hasColumn('trends', 'body')) {
                $table->dropColumn('body');
            }
        });
    }

    public function down(): void
    {
        Schema::table('trends', function (Blueprint $table) {
            if (! Schema::hasColumn('trends', 'title')) {
                $table->string('title')->default('');
            }
            if (! Schema::hasColumn('trends', 'body')) {
                $table->longText('body')->nullable();
            }
        });

        DB::table('trends')->orderBy('id')->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                $caption = (string) ($row->caption ?? '');
                DB::table('trends')->where('id', $row->id)->update([
                    'title' => mb_substr($caption, 0, 255),
                    'body' => $caption,
                ]);
            }
        });
    }
};
