<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\EventResource;
use App\Http\Resources\TicketResource;
use App\Models\Ticket;
use App\Models\TicketPurchase;
use App\Models\TicketTransfer;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TicketController extends ApiController
{
    /**
     * GET /api/v1/tickets
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $paginator = TicketPurchase::where('user_id', $user->id)
            ->with(['event.organizer', 'tickets.event'])
            ->orderByDesc('created_at')
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($paginator, 'Tickets retrieved successfully.', [
            'purchases' => collect($paginator->items())->map(function (TicketPurchase $purchase) {
                return [
                    'id' => $purchase->id,
                    'event' => $purchase->event ? EventResource::summaryOnly($purchase->event) : null,
                    'ticket_type' => $purchase->ticket_type,
                    'quantity' => (int) $purchase->quantity,
                    'total' => (float) $purchase->total,
                    'currency' => $purchase->currency,
                    'status' => $purchase->status,
                    'paid_at' => optional($purchase->paid_at)->toIso8601String(),
                    'tickets' => $purchase->tickets->isEmpty() ? [] : TicketResource::many($purchase->tickets->all()),
                ];
            })->values(),
        ]);
    }

    /**
     * GET /api/v1/tickets/{ticket}
     */
    public function show(Request $request, Ticket $ticket): JsonResponse
    {
        $this->abortUnless($ticket->purchase->user_id === $request->user()->id, 'You do not own this ticket.');

        $ticket->load(['event.organizer', 'purchase']);

        return $this->ok('Ticket retrieved successfully.', [
            'ticket' => TicketResource::one($ticket),
        ]);
    }

    /**
     * GET /api/v1/tickets/{ticket}/download
     */
    public function download(Request $request, Ticket $ticket): mixed
    {
        $this->abortUnless($ticket->purchase->user_id === $request->user()->id, 'You do not own this ticket.');

        $event = $ticket->event;

        $pdf = Pdf::loadView('tickets.pdf', compact('ticket', 'event'))
            ->setPaper('A5', 'portrait');

        return $pdf->download("ticket-{$ticket->ticket_code}.pdf");
    }

    /**
     * POST /api/v1/tickets/{ticket}/transfer
     */
    public function transfer(Request $request, Ticket $ticket): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless((int) $ticket->purchase->user_id === (int) $user->id, 'You do not own this ticket.');

        $validated = $request->validate([
            'recipient_email' => 'required|email|max:255',
        ]);

        if ($validated['recipient_email'] === $user->email) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot transfer a ticket to yourself.',
                'errors' => [],
            ], 422);
        }

        $ticket->transfers()->where('status', 'pending')->update(['status' => 'cancelled']);

        $transfer = TicketTransfer::create([
            'ticket_id' => $ticket->id,
            'sender_id' => $user->id,
            'recipient_email' => $validated['recipient_email'],
            'status' => 'pending',
            'token' => Str::random(40),
        ]);

        \Illuminate\Support\Facades\Mail::to($validated['recipient_email'])
            ->send(new \App\Mail\TicketTransferMail($transfer));

        $recipient = User::where('email', $validated['recipient_email'])->first();
        if ($recipient) {
            \App\Models\Notification::create([
                'user_id' => $recipient->id,
                'title' => 'Ticket Transfer',
                'message' => "{$user->first_name} is transferring you a ticket to {$ticket->event->event_name}.",
                'type' => 'info',
                'related_id' => $transfer->id,
                'related_type' => TicketTransfer::class,
                'action_url' => route('ticket.transfer.accept', $transfer->token),
            ]);
        }

        return $this->ok('Transfer initiated successfully.', [
            'transfer' => [
                'id' => $transfer->id,
                'status' => $transfer->status,
                'recipient_email' => $transfer->recipient_email,
                'token' => $transfer->token,
            ],
        ], 201);
    }

    /**
     * DELETE /api/v1/ticket-transfers/{transfer}
     */
    public function cancelTransfer(Request $request, TicketTransfer $transfer): JsonResponse
    {
        $this->abortUnless((int) $transfer->sender_id === (int) $request->user()->id, 'You may only cancel your own transfers.');

        if ($transfer->status === 'pending') {
            $transfer->update(['status' => 'cancelled']);

            return $this->ok('Transfer cancelled.');
        }

        return response()->json([
            'success' => false,
            'message' => 'Only pending transfers can be cancelled.',
            'errors' => [],
        ], 422);
    }
}