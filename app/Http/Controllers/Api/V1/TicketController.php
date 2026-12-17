<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\EventResource;
use App\Http\Resources\TicketResource;
use App\Http\Resources\UserResource;
use App\Models\Notification;
use App\Models\Ticket;
use App\Models\TicketPurchase;
use App\Models\TicketTransfer;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
            ->where(function ($q) use ($user) {
                $q->whereNull('gifted_by_user_id')
                    ->orWhere('gifted_by_user_id', $user->id)
                    ->orWhere('status', 'paid');
            })
            ->where(function ($q) {
                $q->where('quantity', '>', 0)
                    ->orWhereHas('tickets');
            })
            ->with(['event.organizer', 'tickets.event', 'tickets.checkIn', 'tickets.transfers', 'giftedBy'])
            ->orderByDesc('created_at')
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($paginator, 'Tickets retrieved successfully.', [
            'purchases' => collect($paginator->items())->map(function (TicketPurchase $purchase) {
                $isGift = $purchase->isGift();

                return [
                    'id' => $purchase->id,
                    'event' => $purchase->event ? EventResource::summaryOnly($purchase->event) : null,
                    'ticket_type' => $purchase->ticket_type,
                    'quantity' => (int) $purchase->quantity,
                    'total' => (float) $purchase->total,
                    'currency' => $purchase->currency,
                    'status' => $purchase->status,
                    'paid_at' => optional($purchase->paid_at)->toIso8601String(),
                    'is_gift' => $isGift,
                    'is_anonymous_gift' => (bool) $purchase->is_anonymous_gift,
                    'gift_message' => $isGift ? $purchase->gift_message : null,
                    'gifted_by' => $isGift && ! $purchase->is_anonymous_gift && $purchase->giftedBy
                        ? UserResource::public($purchase->giftedBy)
                        : null,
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
        $purchase = $ticket->purchase;
        $this->abortUnless(
            $purchase !== null && (int) $purchase->user_id === (int) $request->user()->id,
            'You do not own this ticket.'
        );

        $ticket->load(['event.organizer', 'purchase', 'checkIn', 'transfers']);

        return $this->ok('Ticket retrieved successfully.', [
            'ticket' => TicketResource::one($ticket),
        ]);
    }

    /**
     * GET /api/v1/tickets/{ticket}/download
     */
    public function download(Request $request, Ticket $ticket): mixed
    {
        $purchase = $ticket->purchase;
        $this->abortUnless(
            $purchase !== null && (int) $purchase->user_id === (int) $request->user()->id,
            'You do not own this ticket.'
        );

        if ($purchase->status !== 'paid') {
            return $this->transferUnprocessable('Only paid tickets can be downloaded.');
        }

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
        $purchase = $ticket->purchase;
        $this->abortUnless(
            $purchase !== null && (int) $purchase->user_id === (int) $user->id,
            'You do not own this ticket.'
        );

        $validated = $request->validate([
            'recipient_email' => 'required_without:recipient_user_id|nullable|email|max:255',
            'recipient_user_id' => 'required_without:recipient_email|nullable|integer|exists:users,id',
        ]);

        $recipient = ! empty($validated['recipient_user_id'])
            ? User::find($validated['recipient_user_id'])
            : User::where('email', $validated['recipient_email'])->first();

        $recipientEmail = trim((string) ($validated['recipient_email'] ?? $recipient?->email ?? ''));
        if ($recipientEmail === '') {
            return $this->transferUnprocessable('Selected user does not have an email address on file.');
        }

        if (strtolower($recipientEmail) === strtolower((string) $user->email)
            || ($recipient && (int) $recipient->id === (int) $user->id)) {
            return $this->transferUnprocessable('You cannot transfer a ticket to yourself.');
        }

        if ($purchase->status !== 'paid') {
            return $this->transferUnprocessable('Only paid tickets can be transferred.');
        }

        if (\App\Models\TicketCheckIn::where('ticket_id', $ticket->id)->exists() || $ticket->status === 'used') {
            return $this->transferUnprocessable('Checked-in tickets cannot be transferred.');
        }

        if ($ticket->event && ! $ticket->event->isUpcoming()) {
            return $this->transferUnprocessable('Tickets for past events cannot be transferred.');
        }

        $ticket->transfers()->where('status', 'pending')->update(['status' => 'cancelled']);

        $transfer = TicketTransfer::create([
            'ticket_id' => $ticket->id,
            'sender_id' => $user->id,
            'recipient_email' => $recipientEmail,
            'status' => 'pending',
            'token' => Str::random(40),
            'expires_at' => now()->addHours(48),
        ]);

        \Illuminate\Support\Facades\Mail::to($recipientEmail)
            ->send(new \App\Mail\TicketTransferMail($transfer));

        if ($recipient) {
            Notification::record(
                'ticket_transfer',
                $recipient,
                'Ticket transfer',
                ($user->full_name ?: 'Someone')." is transferring you a ticket to {$ticket->event->event_name}.",
                $transfer,
                $user,
                ['transfer_id' => (int) $transfer->id, 'event_name' => $ticket->event->event_name]
            );
        }

        return $this->ok('Transfer initiated successfully.', [
            'transfer' => [
                'id' => $transfer->id,
                'status' => $transfer->status,
                'recipient_email' => $transfer->recipient_email,
                'token' => $transfer->token,
                'expires_at' => optional($transfer->expires_at)->toIso8601String(),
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

    /**
     * GET /api/v1/ticket-transfers — transfers involving the user.
     */
    public function transfers(Request $request): JsonResponse
    {
        $user = $request->user();

        $paginator = TicketTransfer::where('sender_id', $user->id)
            ->orWhere('recipient_email', $user->email)
            ->with(['ticket.event', 'sender'])
            ->latest()
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($paginator, 'Transfers retrieved successfully.', [
            'transfers' => collect($paginator->items())->map(fn (TicketTransfer $transfer) => [
                'id' => $transfer->id,
                'status' => $transfer->status,
                'direction' => (int) $transfer->sender_id === (int) $user->id ? 'outgoing' : 'incoming',
                'recipient_email' => $transfer->recipient_email,
                'sender' => $transfer->sender ? \App\Http\Resources\UserResource::public($transfer->sender) : null,
                'ticket' => $transfer->ticket ? [
                    'id' => $transfer->ticket->id,
                    'ticket_code' => $transfer->ticket->ticket_code,
                    'ticket_type' => $transfer->ticket->ticket_type,
                ] : null,
                'event' => $transfer->ticket?->event ? EventResource::summaryOnly($transfer->ticket->event) : null,
                'expires_at' => optional($transfer->expires_at)->toIso8601String(),
                'created_at' => optional($transfer->created_at)->toIso8601String(),
            ])->values(),
        ]);
    }

    /**
     * POST /api/v1/ticket-transfers/{transfer}/accept
     * Recipient claims the ticket; ownership moves transactionally.
     */
    public function acceptTransfer(Request $request, TicketTransfer $transfer): JsonResponse
    {
        $user = $request->user();

        $this->abortUnless(
            strtolower((string) $transfer->recipient_email) === strtolower((string) $user->email),
            'This transfer was not sent to you.'
        );

        if ($transfer->status !== 'pending') {
            return $this->transferUnprocessable('Only pending transfers can be accepted.');
        }

        if ($transfer->expires_at && $transfer->expires_at->isPast()) {
            $transfer->update(['status' => 'expired']);

            return $this->transferUnprocessable('This transfer has expired.');
        }

        $ticket = DB::transaction(function () use ($transfer, $user) {
            $locked = TicketTransfer::whereKey($transfer->id)->lockForUpdate()->first();

            if ($locked->status !== 'pending') {
                return null;
            }

            $ticket = Ticket::whereKey($locked->ticket_id)->lockForUpdate()->firstOrFail();

            if (\App\Models\TicketCheckIn::where('ticket_id', $ticket->id)->exists() || $ticket->status === 'used') {
                return 'checked_in';
            }

            $originalPurchase = $ticket->purchase;

            $newPurchase = TicketPurchase::create([
                'user_id' => $user->id,
                'event_id' => $ticket->event_id,
                'ticket_type' => $ticket->ticket_type,
                'quantity' => 1,
                'total' => 0,
                'base_total' => 0,
                'currency' => $originalPurchase?->currency ?? config('app.currency', 'UGX'),
                'status' => 'paid',
                'paid_at' => now(),
                'payment_method' => 'transfer',
                'reference_id' => 'TRANSFER-'.$locked->token,
            ]);

            if ($originalPurchase && (int) $originalPurchase->quantity > 0) {
                $originalPurchase->decrement('quantity');
            }

            // Rotate ticket_code & regenerate QR so any screenshot/PDF held by the
            // previous owner is immediately invalidated at the gate.
            $oldQrPath = $ticket->qr_code_path ? public_path($ticket->qr_code_path) : null;
            $newCode = $this->uniqueTicketCode();
            $newQrRelative = $this->generateQrImage($newCode);

            $ticket->update([
                'ticket_purchase_id' => $newPurchase->id,
                'ticket_code' => $newCode,
                'qr_code_path' => $newQrRelative ?? $ticket->qr_code_path,
            ]);

            if ($oldQrPath && $newQrRelative && is_file($oldQrPath)) {
                @unlink($oldQrPath);
            }

            $locked->update(['status' => 'accepted']);

            try {
                app(\App\Services\Marketing\SquadDropService::class)->handleTransferredTicketAccepted(
                    $ticket,
                    $originalPurchase,
                    $newPurchase,
                    $locked->sender,
                    $user
                );
            } catch (\Throwable) {
                // Non-blocking: ticket transfer always succeeds even if squad sync hits an edge case.
            }

            if ($locked->sender) {
                Notification::record(
                    'ticket_transfer',
                    $locked->sender,
                    'Transfer accepted',
                    ($user->full_name ?: 'Someone').' accepted your ticket transfer.',
                    $ticket,
                    $user,
                    ['transfer_id' => (int) $locked->id],
                    'success'
                );
            }

            return $ticket;
        });

        if ($ticket === 'checked_in') {
            return $this->transferUnprocessable('This ticket has already been checked in and cannot be claimed.');
        }

        if (! $ticket) {
            return $this->transferUnprocessable('This transfer is no longer pending.');
        }

        return $this->ok('Transfer accepted.', [
            'ticket' => TicketResource::one($ticket->load(['event', 'purchase', 'checkIn', 'transfers'])),
        ]);
    }

    /**
     * POST /api/v1/ticket-transfers/{transfer}/decline
     */
    public function declineTransfer(Request $request, TicketTransfer $transfer): JsonResponse
    {
        $user = $request->user();

        $this->abortUnless(
            strtolower((string) $transfer->recipient_email) === strtolower((string) $user->email),
            'This transfer was not sent to you.'
        );

        if ($transfer->status !== 'pending') {
            return $this->transferUnprocessable('Only pending transfers can be declined.');
        }

        $transfer->update(['status' => 'declined']);

        if ($transfer->sender) {
            Notification::record(
                'ticket_transfer',
                $transfer->sender,
                'Transfer declined',
                ($user->full_name ?: 'Someone').' declined your ticket transfer.',
                $transfer,
                $user
            );
        }

        return $this->ok('Transfer declined.');
    }

    private function uniqueTicketCode(): string
    {
        do {
            $code = strtoupper(Str::random(12));
        } while (Ticket::where('ticket_code', $code)->exists());

        return $code;
    }

    private function generateQrImage(string $ticketCode): ?string
    {
        try {
            $qrFolder = public_path('storage/qrcodes');
            if (! is_dir($qrFolder)) {
                @mkdir($qrFolder, 0775, true);
            }
            $qrRelative = "storage/qrcodes/{$ticketCode}.png";
            $qrPath = "{$qrFolder}/{$ticketCode}.png";

            $qrCode = QrCode::create($ticketCode)
                ->setSize(300)
                ->setMargin(10)
                ->setEncoding(new Encoding('UTF-8'));

            (new PngWriter())
                ->write($qrCode)
                ->saveToFile($qrPath);

            return $qrRelative;
        } catch (\Throwable $e) {
            Log::warning('QR code regeneration failed during ticket transfer', [
                'ticket_code' => $ticketCode,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function transferUnprocessable(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [],
        ], 422);
    }
}