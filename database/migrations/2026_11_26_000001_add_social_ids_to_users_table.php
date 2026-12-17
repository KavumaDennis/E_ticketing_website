<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'facebook_id')) {
                $table->string('facebook_id')->nullable()->after('google_id')->index();
            }
            if (! Schema::hasColumn('users', 'apple_id')) {
                $table->string('apple_id')->nullable()->after('facebook_id')->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $cols = [];
            if (Schema::hasColumn('users', 'facebook_id')) {
                $cols[] = 'facebook_id';
            }
            if (Schema::hasColumn('users', 'apple_id')) {
                $cols[] = 'apple_id';
            }
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
