<?php

namespace App\Http\Resources;

use App\Models\Ticket;

class TicketResource
{
    public static function one(Ticket $ticket): array
    {
        $event = $ticket->event;

        $checkIn = $ticket->relationLoaded('checkIn')
            ? $ticket->checkIn
            : $ticket->checkIn()->first();

        $pendingTransfer = $ticket->relationLoaded('transfers')
            ? $ticket->transfers->first(fn ($tr) => $tr->status === 'pending' && (! $tr->expires_at || $tr->expires_at->isFuture()))
            : $ticket->transfers()
                ->where('status', 'pending')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->latest('id')
                ->first();

        $isCheckedIn = $checkIn !== null || $ticket->status === 'used';
        $status = $isCheckedIn
            ? 'used'
            : ($pendingTransfer !== null ? 'transferring' : 'valid');

        return [
            'id' => (int) $ticket->id,
            'ticket_code' => $ticket->ticket_code,
            'ticket_type' => $ticket->ticket_type,
            'quantity' => (int) $ticket->quantity,
            'status' => $status,
            'is_checked_in' => $isCheckedIn,
            'checked_in_at' => optional($checkIn?->checked_in_at)->toIso8601String(),
            'pending_transfer' => $pendingTransfer ? [
                'id' => (int) $pendingTransfer->id,
                'recipient_email' => $pendingTransfer->recipient_email,
                'expires_at' => optional($pendingTransfer->expires_at)->toIso8601String(),
            ] : null,
            'qr_code_url' => $ticket->qr_code_path
                ? asset($ticket->qr_code_path)
                : null,
            'event' => [
                'id' => $event?->id,
                'event_name' => $event?->event_name,
                'location' => $event?->location,
                'venue' => $event?->venue,
                'event_date' => optional($event?->event_date)->toDateString(),
            ],
        ];
    }

    public static function many(iterable $tickets): array
    {
        return array_values(array_filter(array_map(
            fn ($ticket) => static::one($ticket),
            iterator_to_array($tickets)
        )));
    }
}
