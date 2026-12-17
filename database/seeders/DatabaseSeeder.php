<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // 1. 👤 Create standard developer accounts safely
        // Regular Attendee User
        User::updateOrCreate(
            ['email' => 'user@example.com'],
            [
                'first_name' => 'Demo',
                'last_name' => 'Attendee',
                'username' => 'demo_attendee',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
            ]
        );

        // Organizer User with linked Organizer profile
        $organizerUser = User::updateOrCreate(
            ['email' => 'organizer@example.com'],
            [
                'first_name' => 'Demo',
                'last_name' => 'Organizer',
                'username' => 'demo_organizer',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
            ]
        );

        Organizer::updateOrCreate(
            ['user_id' => $organizerUser->id],
            [
                'business_name' => 'Apex Event Group',
                'business_email' => 'apex@example.com',
                'business_website' => 'https://apexevents.com',
                'tier' => 'pro',
            ]
        );

        // System Administrator User
        User::updateOrCreate(
            ['email' => 'admin@example.com'],
            [
                'first_name' => 'System',
                'last_name' => 'Administrator',
                'username' => 'system_admin',
                'password' => bcrypt('password'),
                'is_admin' => true,
                'email_verified_at' => now(),
            ]
        );

        // Fallback test@example.com user
        User::updateOrCreate(
            ['email' => 'test@example.com'],
            [
                'first_name' => 'Test',
                'last_name' => 'User',
                'username' => 'test_user',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
            ]
        );

        // 2. 👥 Generate Random Users first
        $this->call(GenerateUsersSeeder::class);

        // 3. 🏢 Generate Random Organizers (properly linking user_id)
        $this->call(OrganizerSeeder::class);

        // 4. 📅 Seed events (only if table is empty and links to random organizers)
        if (\App\Models\Event::count() === 0) {
            $this->call(EventSeeder::class);
        }

        // 5. 📰 Seed trends (only if table is empty)
        if (\App\Models\Trend::count() === 0) {
            $this->call(TrendSeeder::class);
        }

        // 6. ❤️ Seed likes, follows, comments
        $this->call(LikesTableSeeder::class);
        $this->call(OrganizerFollowerSeeder::class);
        $this->call(UserFollowSeeder::class);

        // 7. 🏆 Reward catalogue (idempotent; tuned values are left alone)
        $this->call(RewardCatalogueSeeder::class);
    }
}
