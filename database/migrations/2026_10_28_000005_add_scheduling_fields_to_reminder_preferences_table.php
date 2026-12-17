<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds the fields the on-device reminder scheduler needs: the user's
     * timezone, optional quiet hours, and the last known notification
     * permission state (so the UI can prompt on any device).
     */
    public function up(): void
    {
        Schema::table('reminder_preferences', function (Blueprint $table) {
            $table->string('timezone', 64)->default('Africa/Kampala')->after('sound_enabled');
            $table->boolean('quiet_hours_enabled')->default(false)->after('timezone');
            $table->unsignedTinyInteger('quiet_start_hour')->default(22)->after('quiet_hours_enabled');
            $table->unsignedTinyInteger('quiet_end_hour')->default(7)->after('quiet_start_hour');
            $table->string('permission_status', 16)->default('unknown')->after('quiet_end_hour');
        });
    }

    public function down(): void
    {
        Schema::table('reminder_preferences', function (Blueprint $table) {
            $table->dropColumn([
                'timezone',
                'quiet_hours_enabled',
                'quiet_start_hour',
                'quiet_end_hour',
                'permission_status',
            ]);
        });
    }
};
