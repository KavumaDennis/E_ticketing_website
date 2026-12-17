<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ticket transfers expire 48h after creation (mobile + web contract).
     * Expiry is enforced in queries; backfill existing rows from created_at.
     */
    public function up(): void
    {
        Schema::table('ticket_transfers', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable()->after('token');
        });

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::table('ticket_transfers')
                ->whereNull('expires_at')
                ->update(['expires_at' => DB::raw("datetime(created_at, '+48 hours')")]);
        } else {
            DB::table('ticket_transfers')
                ->whereNull('expires_at')
                ->update(['expires_at' => DB::raw('DATE_ADD(created_at, INTERVAL 48 HOUR)')]);
        }
    }

    public function down(): void
    {
        Schema::table('ticket_transfers', function (Blueprint $table) {
            $table->dropColumn('expires_at');
        });
    }
};
