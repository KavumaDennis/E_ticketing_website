<?php

namespace App\Console\Commands;

use App\Services\Marketing\PromoterWalletService;
use Illuminate\Console\Command;

class ClearPromoterCommissionsCommand extends Command
{
    protected $signature = 'promoter:clear-commissions';

    protected $description = 'Clear matured pending promoter commissions into cashable creator balances';

    public function handle(PromoterWalletService $wallet): int
    {
        $cleared = $wallet->clearEligibleCommissions();
        $this->info("Cleared {$cleared} promoter commission(s).");

        return self::SUCCESS;
    }
}
