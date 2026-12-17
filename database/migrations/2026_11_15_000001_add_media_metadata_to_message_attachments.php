<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * width/height let an image or video bubble reserve its real aspect ratio before the file
 * loads; waveform is the downsampled microphone metering captured while a voice note was
 * recorded, so playback draws the actual recording instead of a generated pattern.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('message_attachments', function (Blueprint $table) {
            $table->unsignedInteger('width')->nullable()->after('duration_seconds');
            $table->unsignedInteger('height')->nullable()->after('width');
            $table->json('waveform')->nullable()->after('height');
        });
    }

    public function down(): void
    {
        Schema::table('message_attachments', function (Blueprint $table) {
            $table->dropColumn(['width', 'height', 'waveform']);
        });
    }
};
