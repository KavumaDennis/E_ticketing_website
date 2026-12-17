<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('feed_signals')) {
            return;
        }

        Schema::create('feed_signals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('entity_type', 24); // trend | event | postcard
            $table->unsignedBigInteger('entity_id');
            $table->string('signal', 32); // impression | dwell | watch_complete | skip | not_interested | click
            $table->unsignedInteger('duration_ms')->default(0);
            $table->decimal('watch_ratio', 5, 3)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'entity_type', 'signal', 'created_at'], 'feed_signals_user_type_sig_idx');
            $table->index(['entity_type', 'entity_id', 'signal', 'created_at'], 'feed_signals_entity_sig_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feed_signals');
    }
};
