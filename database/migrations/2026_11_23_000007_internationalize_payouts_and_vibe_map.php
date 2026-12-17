<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promoter_payout_requests', function (Blueprint $table) {
            // Allow PayPal/Wise emails, IBANs, or international phone numbers up to 160 chars.
            $table->string('phone', 160)->change();
            if (! Schema::hasColumn('promoter_payout_requests', 'country_code')) {
                $table->string('country_code', 8)->nullable()->after('currency');
            }
            if (! Schema::hasColumn('promoter_payout_requests', 'payout_details')) {
                $table->json('payout_details')->nullable()->after('account_name');
            }
        });

        Schema::table('events', function (Blueprint $table) {
            if (! Schema::hasColumn('events', 'country')) {
                $table->string('country', 80)->nullable()->after('city');
            }
        });

        Schema::table('vibe_heat_snapshots', function (Blueprint $table) {
            if (! Schema::hasColumn('vibe_heat_snapshots', 'country')) {
                $table->string('country', 80)->nullable()->after('city');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vibe_heat_snapshots', function (Blueprint $table) {
            if (Schema::hasColumn('vibe_heat_snapshots', 'country')) {
                $table->dropColumn('country');
            }
        });

        Schema::table('events', function (Blueprint $table) {
            if (Schema::hasColumn('events', 'country')) {
                $table->dropColumn('country');
            }
        });

        Schema::table('promoter_payout_requests', function (Blueprint $table) {
            if (Schema::hasColumn('promoter_payout_requests', 'payout_details')) {
                $table->dropColumn('payout_details');
            }
            if (Schema::hasColumn('promoter_payout_requests', 'country_code')) {
                $table->dropColumn('country_code');
            }
        });
    }
};
