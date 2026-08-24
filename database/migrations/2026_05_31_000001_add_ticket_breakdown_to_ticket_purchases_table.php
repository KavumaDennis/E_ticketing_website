<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_purchases', function (Blueprint $table) {
            if (!Schema::hasColumn('ticket_purchases', 'ticket_breakdown')) {
                $table->json('ticket_breakdown')->nullable()->after('quantity');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ticket_purchases', function (Blueprint $table) {
            if (Schema::hasColumn('ticket_purchases', 'ticket_breakdown')) {
                $table->dropColumn('ticket_breakdown');
            }
        });
    }
};
