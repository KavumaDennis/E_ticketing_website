<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'account_type')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('account_type', 20)->default('user')->after('is_admin');
            });
        }

        if (! Schema::hasColumn('events', 'created_by_user_id')) {
            Schema::table('events', function (Blueprint $table) {
                $table->foreignId('created_by_user_id')
                    ->nullable()
                    ->after('organizer_id')
                    ->constrained('users')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('organizers', 'upgraded_via')) {
            Schema::table('organizers', function (Blueprint $table) {
                $table->string('upgraded_via', 24)->default('manual')->after('is_verified');
                $table->timestamp('auto_upgraded_at')->nullable()->after('upgraded_via');
            });
        }

        // Backfill existing organizers' users as account_type = 'organizer'
        $organizerUserIds = DB::table('organizers')
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->unique()
            ->all();

        if (! empty($organizerUserIds)) {
            DB::table('users')
                ->whereIn('id', $organizerUserIds)
                ->update(['account_type' => 'organizer']);
        }

        // Backfill events.created_by_user_id from organizers.user_id (driver-agnostic for MySQL & SQLite)
        $eventsToBackfill = DB::table('events')
            ->join('organizers', 'events.organizer_id', '=', 'organizers.id')
            ->whereNull('events.created_by_user_id')
            ->whereNotNull('organizers.user_id')
            ->select('events.id as event_id', 'organizers.user_id as owner_id')
            ->get();

        foreach ($eventsToBackfill as $row) {
            DB::table('events')
                ->where('id', $row->event_id)
                ->update(['created_by_user_id' => $row->owner_id]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('events', 'created_by_user_id')) {
            Schema::table('events', function (Blueprint $table) {
                $table->dropForeign(['created_by_user_id']);
                $table->dropColumn('created_by_user_id');
            });
        }

        if (Schema::hasColumn('users', 'account_type')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('account_type');
            });
        }

        if (Schema::hasColumn('organizers', 'upgraded_via')) {
            Schema::table('organizers', function (Blueprint $table) {
                $table->dropColumn(['upgraded_via', 'auto_upgraded_at']);
            });
        }
    }
};
