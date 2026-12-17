<?php

namespace Database\Seeders;

use App\Models\AchievementDefinition;
use App\Models\ReputationLevel;
use App\Models\RewardRule;
use Illuminate\Database\Seeder;

/**
 * Seeds the configurable reward catalogue once. firstOrCreate is deliberate:
 * re-running the seeder must not overwrite values an administrator has tuned.
 */
class RewardCatalogueSeeder extends Seeder
{
    public function run(): void
    {
        foreach ((array) config('rewards.rules', []) as $key => $rule) {
            RewardRule::firstOrCreate(['key' => $key], array_merge($rule, ['key' => $key]));
        }

        foreach ((array) config('rewards.achievements', []) as $achievement) {
            AchievementDefinition::firstOrCreate(['key' => $achievement['key']], $achievement);
        }

        foreach ((array) config('rewards.levels', []) as $level) {
            ReputationLevel::firstOrCreate(['key' => $level['key']], $level);
        }
    }
}
