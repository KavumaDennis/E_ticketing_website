<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            if (! Schema::hasColumn('events', 'latitude')) {
                $table->decimal('latitude', 10, 7)->nullable()->after('venue');
            }
            if (! Schema::hasColumn('events', 'longitude')) {
                $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            }
            if (! Schema::hasColumn('events', 'city')) {
                $table->string('city', 80)->nullable()->index()->after('longitude');
            }
            if (! Schema::hasColumn('events', 'geohash')) {
                $table->string('geohash', 12)->nullable()->index()->after('city');
            }
        });

        if (! Schema::hasTable('vibe_heat_snapshots')) {
            Schema::create('vibe_heat_snapshots', function (Blueprint $table) {
                $table->id();
                $table->string('entity_type', 16); // event | place
                $table->unsignedBigInteger('entity_id');
                $table->decimal('latitude', 10, 7);
                $table->decimal('longitude', 10, 7);
                $table->string('city', 80)->nullable()->index();
                $table->string('geohash', 12)->nullable()->index();
                $table->unsignedTinyInteger('vibe_score')->default(0);
                $table->string('tier', 20)->default('cold'); // on_fire | heating_up | chill | cold
                $table->string('trend_velocity', 16)->default('steady'); // rising | steady | cooling
                $table->unsignedInteger('active_streams_count')->default(0);
                $table->unsignedInteger('recent_moments_count')->default(0);
                $table->unsignedInteger('recent_checkins_count')->default(0);
                $table->unsignedInteger('recent_sales_count')->default(0);
                $table->unsignedInteger('presence_count')->default(0);
                $table->timestamp('computed_at')->useCurrent();
                $table->timestamps();

                $table->unique(['entity_type', 'entity_id']);
                $table->index(['latitude', 'longitude']);
            });
        }

        if (! Schema::hasTable('vibe_presence_pings')) {
            Schema::create('vibe_presence_pings', function (Blueprint $table) {
                $table->id();
                $table->string('session_hash', 64)->unique();
                $table->string('geohash_cell', 12)->index();
                $table->decimal('cell_lat', 9, 6);
                $table->decimal('cell_lng', 9, 6);
                $table->string('city', 80)->nullable()->index();
                $table->timestamp('expires_at')->useCurrent()->index();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vibe_presence_pings');
        Schema::dropIfExists('vibe_heat_snapshots');

        Schema::table('events', function (Blueprint $table) {
            foreach (['geohash', 'city', 'longitude', 'latitude'] as $col) {
                if (Schema::hasColumn('events', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
