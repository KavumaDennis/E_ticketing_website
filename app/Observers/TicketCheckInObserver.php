<?php

namespace App\Observers;

use App\Models\Notification;
use App\Models\TicketCheckIn;
use App\Models\TicketGiftOrder;
use App\Models\TicketPurchase;
use App\Services\RewardEngine;

class TicketCheckInObserver
{
    /**
     * Only a successful door scan counts as attendance, so this is the single
     * place verified-attendance rewards and badges are earned.
     */
    public function created(TicketCheckIn $checkIn): void
    {
        $user = $checkIn->user;

        if ($user === null) {
            return;
        }

        RewardEngine::evaluateAttendance($user, $checkIn);
        $this->revealSecretAdmirerGifts($user->id, (int) $checkIn->event_id);
    }

    /**
     * If a Secret Admirer gift had reveal_at_checkin=true, reveal the gifter's identity
     * once both the recipient and the gifter have checked in at the event.
     */
    private function revealSecretAdmirerGifts(int $userId, int $eventId): void
    {
        $orders = TicketGiftOrder::where('status', 'paid')
            ->where('is_anonymous', true)
            ->where('reveal_at_checkin', true)
            ->whereNull('revealed_at')
            ->where(function ($q) use ($userId) {
                $q->where('recipient_id', $userId)->orWhere('gifter_id', $userId);
            })
            ->whereHas('purchases', fn ($q) => $q->where('event_id', $eventId))
            ->with(['gifter', 'recipient', 'purchases'])
            ->get();

        foreach ($orders as $order) {
            $otherUserId = (int) $order->recipient_id === $userId
                ? (int) $order->gifter_id
                : (int) $order->recipient_id;

            $otherCheckedIn = TicketCheckIn::where('user_id', $otherUserId)
                ->where('event_id', $eventId)
                ->exists();

            if (! $otherCheckedIn) {
                continue;
            }

            $order->forceFill(['revealed_at' => now()])->save();

            TicketPurchase::where('gift_order_id', $order->id)
                ->update(['is_anonymous_gift' => false]);

            if ($order->recipient && $order->gifter) {
                $gifterName = $order->gifter->full_name ?: '@'.$order->gifter->username;
                Notification::record(
                    'wishlist_secret_revealed',
                    $order->recipient,
                    'Secret Admirer Revealed!',
                    "You and {$gifterName} both checked in — they were your Secret Admirer!",
                    $order,
                    $order->gifter,
                    ['gift_order_id' => (int) $order->id, 'event_id' => $eventId],
                    'success'
                );
            }
        }
    }
}
