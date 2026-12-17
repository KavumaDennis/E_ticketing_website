<?php

use App\Models\Hashtag;
use App\Models\Trend;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hashtag_trend')) {
            Schema::create('hashtag_trend', function (Blueprint $table) {
                $table->id();
                $table->foreignId('hashtag_id')->constrained('hashtags')->cascadeOnDelete();
                $table->foreignId('trend_id')->constrained('trends')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['hashtag_id', 'trend_id']);
            });
        }

        // Backfill hashtags from existing trends (captions + interest_tags)
        if (Schema::hasTable('trends') && Schema::hasTable('hashtags')) {
            Trend::query()->chunkById(100, function ($trends) {
                foreach ($trends as $trend) {
                    $trend->syncHashtags();
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hashtag_trend');
    }
};
