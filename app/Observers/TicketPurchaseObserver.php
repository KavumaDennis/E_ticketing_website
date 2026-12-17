<?php

namespace App\Observers;

use App\Models\EventRecommendation;
use App\Models\PaymentFlag;
use App\Models\TicketPurchase;
use App\Services\EventCommunityService;
use App\Services\NotificationService;
use App\Services\RewardEngine;
use App\Services\RewardService;
use Illuminate\Support\Facades\Schema;

class TicketPurchaseObserver
{
    /**
     * Handle the TicketPurchase "created" event.
     */
    public function created(TicketPurchase $ticketPurchase): void
    {
        $this->flagFraudRisk($ticketPurchase);

        // A transfer can be created already paid, so the transition is handled here too.
        if ($ticketPurchase->status === 'paid') {
            $this->handlePaid($ticketPurchase);
        }
    }

    /**
     * Handle the TicketPurchase "updated" event.
     */
    public function updated(TicketPurchase $ticketPurchase): void
    {
        if (! $ticketPurchase->wasChanged('status') || $ticketPurchase->status !== 'paid') {
            return;
        }

        $this->handlePaid($ticketPurchase);
        $this->alertLowStock($ticketPurchase);
    }

    /**
     * Handle the TicketPurchase "deleted" event.
     */
    public function deleted(TicketPurchase $ticketPurchase): void
    {
        //
    }

    /**
     * Handle the TicketPurchase "restored" event.
     */
    public function restored(TicketPurchase $ticketPurchase): void
    {
        //
    }

    /**
     * Handle the TicketPurchase "force deleted" event.
     */
    public function forceDeleted(TicketPurchase $ticketPurchase): void
    {
        //
    }

    /**
     * A paid ticket makes someone *eligible* for the community and pays the
     * purchase reward. It deliberately does not add them to the conversation:
     * joining is the buyer's decision, and ticket ownership is not attendance.
     */
    private function handlePaid(TicketPurchase $ticketPurchase): void
    {
        $event = $ticketPurchase->event;

        if ($event === null) {
            return;
        }

        EventCommunityService::ensureForEvent($event);

        // Transferred tickets are zero-cost ownership handoffs, not new sales.
        // Never grant purchase reputation/tokens or convert referrals on transfers.
        if ($ticketPurchase->payment_method === 'transfer') {
            return;
        }

        RewardService::earnForPaidPurchase($ticketPurchase);

        $this->convertRecommendations($ticketPurchase, (int) $event->id);
    }

    /**
     * A ticket bought by the person an event was recommended to is the only
     * proof that a recommendation worked, so that is when the referrer is paid.
     */
    private function convertRecommendations(TicketPurchase $ticketPurchase, int $eventId): void
    {
        if (! $ticketPurchase->user_id) {
            return;
        }

        $recommendations = EventRecommendation::where('event_id', $eventId)
            ->where('recipient_id', $ticketPurchase->user_id)
            ->whereNull('converted_at')
            ->with('referrer')
            ->get();

        foreach ($recommendations as $recommendation) {
            $recommendation->converted_at = now();
            $recommendation->save();

            if ($recommendation->referrer !== null) {
                RewardEngine::evaluateRecommendation($recommendation->referrer, $recommendation);
            }
        }
    }

    private function flagFraudRisk(TicketPurchase $ticketPurchase): void
    {
        $thresholds = config('monetization.fraud', []);
        $maxQty = $thresholds['max_quantity'] ?? 10;
        $maxTotalBase = $thresholds['max_total_base'] ?? 1000000;
        $maxPerDay = $thresholds['max_purchases_per_day'] ?? 3;

        $totalBase = $ticketPurchase->total_base
            ?? (($ticketPurchase->base_total ?? 0) + ($ticketPurchase->service_fee ?? 0));

        $reasons = [];
        if ($ticketPurchase->quantity >= $maxQty) {
            $reasons[] = "High quantity: {$ticketPurchase->quantity}";
        }
        if ($totalBase >= $maxTotalBase) {
            $reasons[] = "High total base amount: {$totalBase}";
        }

        if ($ticketPurchase->user_id) {
            $todayCount = TicketPurchase::where('user_id', $ticketPurchase->user_id)
                ->whereDate('created_at', now()->toDateString())
                ->count();
            if ($todayCount > $maxPerDay) {
                $reasons[] = "High daily purchases: {$todayCount}";
            }
        }

        if (! empty($reasons) && Schema::hasTable('payment_flags')) {
            PaymentFlag::create([
                'ticket_purchase_id' => $ticketPurchase->id,
                'type' => 'fraud',
                'status' => 'open',
                'source' => 'system',
                'reason' => implode(' | ', $reasons),
            ]);
        }
    }

    private function alertLowStock(TicketPurchase $ticketPurchase): void
    {
        $event = $ticketPurchase->event;

        if ($event === null) {
            return;
        }

        $type = $ticketPurchase->ticket_type;
        $totalQty = $event->{$type.'_quantity'};

        if ($totalQty === null) {
            return;
        }

        $soldQty = TicketPurchase::where('event_id', $event->id)
            ->where('ticket_type', $type)
            ->where('status', 'paid')
            ->sum('quantity');

        $remaining = $totalQty - $soldQty;

        if ($remaining > 10 || $remaining <= 0) {
            return;
        }

        $notificationService = new NotificationService();

        $organizerUser = $event->organizer?->user;
        if ($organizerUser) {
            $notificationService->send(
                $organizerUser,
                "Low Ticket Alert: {$event->event_name}",
                "Only {$remaining} {$type} tickets left for your event!",
                'warning',
                $event,
                route('event.show', $event->id)
            );
        }

        if (in_array($remaining, [10, 5, 1], true)) {
            $savedUsers = \App\Models\SavedEvent::where('event_id', $event->id)
                ->with('user')
                ->get()
                ->pluck('user');

            foreach ($savedUsers as $user) {
                if ($user === null) {
                    continue;
                }

                $notificationService->send(
                    $user,
                    'Hurry! Tickets Running Low',
                    "Only {$remaining} tickets left for '{$event->event_name}'. Secure yours now!",
                    'warning',
                    $event,
                    route('event.show', $event->id)
                );
            }
        }
    }
}
