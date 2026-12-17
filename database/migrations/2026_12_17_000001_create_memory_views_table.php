<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('memory_views')) {
            return;
        }

        Schema::create('memory_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('memory_id')->constrained('memories')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('viewed_at')->nullable();
            $table->timestamps();

            $table->unique(['memory_id', 'user_id']);
            $table->index(['memory_id', 'viewed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memory_views');
    }
};
