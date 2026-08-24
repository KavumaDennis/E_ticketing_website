<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

class BootstrapCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:bootstrap';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Setup and seed the local development environment in one step';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info("🚀 Starting local environment bootstrap flow for Akavaako...");

        // 1. Copy .env if not exists
        if (!File::exists(base_path('.env'))) {
            $this->comment("📝 .env file not found. Copying .env.example to .env...");
            File::copy(base_path('.env.example'), base_path('.env'));
            $this->info("✅ Created .env file successfully.");
        } else {
            $this->info("✅ .env file already exists.");
        }

        // Reload configuration to ensure we pick up the newly created .env if applicable
        if (function_exists('apc_clear_cache')) {
            apc_clear_cache();
        }

        // 2. Setup SQLite database if SQLite connection is configured in .env
        $envContent = File::get(base_path('.env'));
        
        $dbConnection = 'sqlite';
        if (preg_match('/^DB_CONNECTION=(.*)$/m', $envContent, $matches)) {
            $dbConnection = trim($matches[1]);
        }

        if ($dbConnection === 'sqlite') {
            $dbDatabase = database_path('database.sqlite');
            if (preg_match('/^DB_DATABASE=(.*)$/m', $envContent, $matches)) {
                $customPath = trim($matches[1]);
                if ($customPath !== ':memory:') {
                    $dbDatabase = $customPath;
                }
            }

            if (!File::exists($dbDatabase)) {
                $this->comment("🗄️ SQLite connection detected. Creating {$dbDatabase} database file...");
                File::ensureDirectoryExists(dirname($dbDatabase));
                File::put($dbDatabase, '');
                $this->info("✅ Created database file successfully.");
            } else {
                $this->info("✅ SQLite database file already exists.");
            }
        }

        // 3. Generate key if not set
        $hasKey = false;
        if (preg_match('/^APP_KEY=(.+)$/m', $envContent, $matches)) {
            if (trim($matches[1]) !== '') {
                $hasKey = true;
            }
        }

        if (!$hasKey) {
            $this->comment("🔑 Application key is not set. Generating key...");
            Artisan::call('key:generate', ['--force' => true]);
            $this->info("✅ Application key generated successfully.");
        } else {
            $this->info("✅ Application key already set.");
        }

        // 4. Run Migrations and Seed
        $this->comment("🔄 Running database migrations and seeding demo data (migrate:fresh --seed)...");
        try {
            Artisan::call('migrate:fresh', [
                '--seed' => true,
                '--force' => true
            ]);
            $this->info("✅ Database migrated and seeded with demo data.");
            $this->line(Artisan::output());
        } catch (\Exception $e) {
            $this->error("❌ Database migration/seeding failed: " . $e->getMessage());
            $this->line("Please verify your database connection credentials in your .env file.");
            return Command::FAILURE;
        }

        // 5. Assets compilation
        $this->comment("📦 Installing NPM dependencies and compiling assets (this might take a moment)...");
        
        $npmInstallCode = 0;
        $npmBuildCode = 0;
        
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            // Windows execution
            passthru('npm install', $npmInstallCode);
            passthru('npm run build', $npmBuildCode);
        } else {
            // Linux / Unix execution
            system('npm install', $npmInstallCode);
            system('npm run build', $npmBuildCode);
        }

        if ($npmInstallCode === 0 && $npmBuildCode === 0) {
            $this->info("✅ Assets compiled successfully via Vite.");
        } else {
            $this->warn("⚠️ Assets compilation completed with some issues. If pages lack styling, run 'npm install && npm run build' manually.");
        }

        $this->info("\n🎉 Akavaako is successfully bootstrapped!");
        $this->info("-----------------------------------------------------------------");
        $this->info("👤 Demo Attendee:  user@example.com (password: password)");
        $this->info("🏢 Demo Organizer: organizer@example.com (password: password)");
        $this->info("👑 Admin Account:  admin@example.com (password: password)");
        $this->info("-----------------------------------------------------------------");
        $this->info("Run 'php artisan serve' to start your local development server.");

        return Command::SUCCESS;
    }
}
