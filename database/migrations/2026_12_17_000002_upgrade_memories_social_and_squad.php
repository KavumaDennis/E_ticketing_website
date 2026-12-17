<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('memories') && ! Schema::hasColumn('memories', 'is_pinned')) {
            Schema::table('memories', function (Blueprint $table) {
                $table->boolean('is_pinned')->default(false)->after('privacy');
            });
        }

        if (! Schema::hasTable('memory_collaborators')) {
            Schema::create('memory_collaborators', function (Blueprint $table) {
                $table->id();
                $table->foreignId('memory_id')->constrained('memories')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('role', 24)->default('contributor');
                $table->timestamps();

                $table->unique(['memory_id', 'user_id']);
                $table->index(['user_id', 'memory_id']);
            });
        }

        if (! Schema::hasTable('memory_likes')) {
            Schema::create('memory_likes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('memory_id')->constrained('memories')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['memory_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('memory_comments')) {
            Schema::create('memory_comments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('memory_id')->constrained('memories')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedBigInteger('parent_id')->nullable();
                $table->string('comment', 500);
                $table->timestamps();

                $table->index(['memory_id', 'parent_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('memory_comments');
        Schema::dropIfExists('memory_likes');
        Schema::dropIfExists('memory_collaborators');

        if (Schema::hasTable('memories') && Schema::hasColumn('memories', 'is_pinned')) {
            Schema::table('memories', function (Blueprint $table) {
                $table->dropColumn('is_pinned');
            });
        }
    }
};
