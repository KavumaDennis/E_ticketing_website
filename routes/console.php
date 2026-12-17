<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('experiences:prune')->hourly();
// Disabled: hard-deleting past events destroys order history, organizer payouts,
// verified attendance, memories, and community archives.
// Schedule::command('events:delete-expired')->daily();
Schedule::command('posts:prune-expired')->hourly();
Schedule::command('matching:expire')->everyTenMinutes();
Schedule::command('messages:prune-orphan-attachments')->daily();

Artisan::command('wishlist:credit-expired-pools', function (\App\Services\EngagementEcosystemService $ecosystem) {
    $expired = \App\Models\WishlistGiftPool::where('status', \App\Models\WishlistGiftPool::STATUS_OPEN)
        ->where(function ($q) {
            $q->whereNotNull('expires_at')->where('expires_at', '<', now());
        })
        ->get();

    foreach ($expired as $pool) {
        $ecosystem->creditExpiredPoolToWallet($pool);
    }
    $this->info('Processed '.$expired->count().' expired wishlist pools.');
})->purpose('Credit raised funds from expired open wishlist pools to recipient reward wallets');

Schedule::command('wishlist:credit-expired-pools')->hourly();
