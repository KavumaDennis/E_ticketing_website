<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Notification;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\TicketTransfer;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class TicketController extends Controller
{
    public function show($code)
    {
        $ticket = Ticket::where('ticket_code', $code)->firstOrFail();

        if (! auth()->check() || (int) $ticket->purchase?->user_id !== (int) auth()->id()) {
            abort(403, 'Unauthorized access to ticket.');
        }

        $event = $ticket->event ?? null;

        return view('tickets.show', compact('ticket', 'event'));
    }

    public function viewPurchase(Request $request, TicketPurchase $purchase)
    {
        if (! auth()->check() || (int) $purchase->user_id !== (int) auth()->id()) {
            abort(403, 'Unauthorized access to purchase.');
        }

        $tickets = $purchase->tickets;
        $event = $purchase->event;

        $conversation = Conversation::query()
            ->where('is_group', true)
            ->where('event_id', $event?->id)
            ->first();

        $alreadyInGroup = $conversation
            ? $conversation->participants()->where('user_id', auth()->id())->exists()
            : false;

        $shouldPromptJoinGroup = (bool) ($event?->id)
            && ! $alreadyInGroup
            && ($request->boolean('join_group') || session()->has('prompt_join_group_event_id'));

        return view('ticket.index', compact('purchase', 'tickets', 'event', 'shouldPromptJoinGroup', 'alreadyInGroup'));
    }

    public function download($code)
    {
        $ticket = Ticket::where('ticket_code', $code)->firstOrFail();

        if (! auth()->check() || (int) $ticket->purchase?->user_id !== (int) auth()->id()) {
            abort(403, 'Unauthorized download attempt.');
        }

        $event = $ticket->event ?? null;

        $pdf = Pdf::loadView('tickets.pdf', compact('ticket', 'event'))
            ->setPaper('A5', 'portrait');

        return $pdf->download("ticket-{$ticket->ticket_code}.pdf");
    }

    public function transfer(Request $request, Ticket $ticket)
    {
        $request->validate([
            'recipient_email' => 'required|email|max:255',
        ]);

        $user = auth()->user();
        if (! $user || (int) $ticket->purchase?->user_id !== (int) $user->id) {
            abort(403);
        }

        if (strtolower($request->recipient_email) === strtolower((string) $user->email)) {
            return back()->with('error', 'You cannot transfer a ticket to yourself.');
        }

        if ($ticket->purchase?->status !== 'paid') {
            return back()->with('error', 'Only paid tickets can be transferred.');
        }

        if (TicketCheckIn::where('ticket_id', $ticket->id)->exists()) {
            return back()->with('error', 'Checked-in tickets cannot be transferred.');
        }

        if ($ticket->event && ! $ticket->event->isUpcoming()) {
            return back()->with('error', 'Tickets for past events cannot be transferred.');
        }

        $ticket->transfers()->where('status', 'pending')->update(['status' => 'cancelled']);

        $transfer = TicketTransfer::create([
            'ticket_id' => $ticket->id,
            'sender_id' => $user->id,
            'recipient_email' => $request->recipient_email,
            'status' => 'pending',
            'token' => Str::random(40),
            'expires_at' => now()->addHours(48),
        ]);

        Mail::to($request->recipient_email)->send(new \App\Mail\TicketTransferMail($transfer));

        $recipient = User::where('email', $request->recipient_email)->first();
        if ($recipient) {
            Notification::record(
                'ticket_transfer',
                $recipient,
                'Ticket Transfer Incoming',
                $user->first_name." is transferring a ticket for {$ticket->event->event_name} to you.",
                $transfer,
                $user,
                ['transfer_id' => (int) $transfer->id, 'event_name' => $ticket->event->event_name],
                'info'
            );
        }

        return back()->with('success', 'Transfer initiated successfully! An email has been sent to the recipient.');
    }

    public function processTransfer($token)
    {
        $transfer = TicketTransfer::where('token', $token)
            ->where('status', 'pending')
            ->with(['ticket.event', 'sender'])
            ->firstOrFail();

        if (strtolower((string) $transfer->recipient_email) !== strtolower((string) auth()->user()?->email)) {
            abort(403, 'This ticket transfer was not addressed to your account.');
        }

        return view('tickets.transfer-confirm', compact('transfer'));
    }

    public function confirmTransfer($token)
    {
        $transfer = TicketTransfer::where('token', $token)
            ->where('status', 'pending')
            ->firstOrFail();

        $user = auth()->user();

        if (! $user || strtolower((string) $transfer->recipient_email) !== strtolower((string) $user->email)) {
            abort(403, 'This ticket transfer was not addressed to your account.');
        }

        if ($transfer->expires_at && $transfer->expires_at->isPast()) {
            $transfer->update(['status' => 'expired']);

            return redirect()->route('user.dashboard.tickets')->with('error', 'This ticket transfer has expired.');
        }

        $claimed = DB::transaction(function () use ($transfer, $user) {
            $locked = TicketTransfer::whereKey($transfer->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'pending') {
                return null;
            }

            $ticket = Ticket::whereKey($locked->ticket_id)->lockForUpdate()->firstOrFail();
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

            $ticket->update([
                'ticket_purchase_id' => $newPurchase->id,
            ]);

            $locked->update(['status' => 'accepted']);

            return [$ticket, $newPurchase, $locked];
        });

        if (! $claimed) {
            return redirect()->route('user.dashboard.tickets')->with('error', 'This transfer is no longer pending.');
        }

        [$ticket, $newPurchase, $locked] = $claimed;

        if ($locked->sender) {
            Notification::record(
                'ticket_transfer',
                $locked->sender,
                'Transfer Accepted!',
                "{$user->first_name} has accepted your ticket transfer for {$ticket->event->event_name}.",
                $ticket,
                $user,
                ['transfer_id' => (int) $locked->id],
                'success'
            );
        }

        Notification::record(
            'ticket_transfer',
            $user,
            'Ticket Claimed',
            "You have successfully claimed the ticket for {$ticket->event->event_name}. You can find it in your dashboard.",
            $newPurchase,
            $locked->sender,
            ['transfer_id' => (int) $locked->id],
            'success'
        );

        return redirect()->route('user.dashboard.tickets')->with('success', 'Ticket added to your dashboard successfully!');
    }

    public function cancelTransfer(TicketTransfer $transfer)
    {
        if (! auth()->check() || (int) $transfer->sender_id !== (int) auth()->id()) {
            abort(403);
        }

        if ($transfer->status === 'pending') {
            $transfer->update(['status' => 'cancelled']);

            return back()->with('success', 'Transfer cancelled.');
        }

        return back()->with('error', 'Only pending transfers can be cancelled.');
    }
}
