<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The API treats end_time as optional (`sometimes|nullable`) and the mobile
 * composer allows leaving it blank, but the original column was NOT NULL.
 * A missing end time therefore caused a 500 during event creation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->time('end_time')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('events')->whereNull('end_time')->update(['end_time' => DB::raw('start_time')]);

        Schema::table('events', function (Blueprint $table) {
            $table->time('end_time')->nullable(false)->change();
        });
    }
};
