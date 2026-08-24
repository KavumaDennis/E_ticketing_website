<?php

namespace App\Http\Resources;

use App\Models\Ticket;

class TicketResource
{
    public static function one(Ticket $ticket): array
    {
        $event = $ticket->event;

        return [
            'id' => $ticket->id,
            'ticket_code' => $ticket->ticket_code,
            'ticket_type' => $ticket->ticket_type,
            'quantity' => (int) $ticket->quantity,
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