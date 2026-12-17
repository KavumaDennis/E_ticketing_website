@extends('layouts.admin')

@section('title', 'Tickets, Check-Ins & Transfers')

@section('content')
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('admin.tickets', ['tab' => 'tickets']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'tickets' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Tickets ({{ $counts['tickets'] }} · {{ $counts['checked_in'] }} checked in)</a>
            <a href="{{ route('admin.tickets', ['tab' => 'transfers']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'transfers' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Ticket Transfers ({{ $counts['transfers'] }})</a>
        </div>

        <form method="GET" action="{{ route('admin.tickets') }}" class="flex gap-2">
            <input type="hidden" name="tab" value="tickets">
            <input type="text" name="search" value="{{ $search }}" placeholder="Search ticket code or event..." class="px-3 py-1.5 rounded-xl bg-black/50 border border-white/15 text-xs text-white">
            <button class="px-4 py-1.5 rounded-lg bg-orange-400 text-black font-bold text-xs uppercase">Search</button>
        </form>
    </div>

    @if($tab === 'tickets')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Ticket Code</th>
                            <th class="px-5 py-3.5">Event & Type</th>
                            <th class="px-5 py-3.5">Holder</th>
                            <th class="px-5 py-3.5">Check-In Status</th>
                            <th class="px-5 py-3.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($tickets as $t)
                            <tr class="hover:bg-zinc-800/40">
                                <td class="px-5 py-3 font-mono font-bold text-orange-400">{{ $t->ticket_code }}</td>
                                <td class="px-5 py-3">
                                    <div class="text-white font-semibold">{{ $t->event->event_name ?? 'Event #'.$t->event_id }}</div>
                                    <div class="text-zinc-400 uppercase font-mono">{{ $t->ticket_type }} ×{{ $t->quantity }}</div>
                                </td>
                                <td class="px-5 py-3 text-zinc-300">{{ $t->purchase?->user?->first_name ?? 'Guest' }} {{ $t->purchase?->user?->last_name ?? '' }}</td>
                                <td class="px-5 py-3">
                                    @if($t->checkIn)
                                        <span class="px-2 py-0.5 rounded bg-green-500/15 text-green-400 border border-green-500/30 font-bold uppercase text-[10px]">✓ Checked In</span>
                                    @else
                                        <span class="px-2 py-0.5 rounded bg-zinc-800 text-zinc-400 font-bold uppercase text-[10px]">Unused</span>
                                    @endif
                                </td>
                                <td class="px-5 py-3 text-right space-x-2">
                                    <form action="{{ route('admin.tickets.toggle-checkin', $t->id) }}" method="POST" class="inline">
                                        @csrf
                                        <button class="text-orange-400 hover:underline font-bold uppercase">{{ $t->checkIn ? 'Revoke Check-In' : 'Check In' }}</button>
                                    </form>
                                    <form action="{{ route('admin.tickets.delete', $t->id) }}" method="POST" class="inline" onsubmit="return confirm('Delete this ticket?')">
                                        @csrf @method('DELETE')
                                        <button class="text-red-400 hover:underline font-bold uppercase">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-6 py-10 text-center text-zinc-500">No tickets found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="p-4 border-t border-zinc-800">{{ $tickets->links() }}</div>
        </div>
    @else
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Ticket & Event</th>
                            <th class="px-5 py-3.5">Sender → Recipient Email</th>
                            <th class="px-5 py-3.5">Status</th>
                            <th class="px-5 py-3.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($transfers as $tr)
                            <tr>
                                <td class="px-5 py-3">
                                    <div class="font-mono text-orange-400">{{ $tr->ticket->ticket_code ?? 'Ticket #'.$tr->ticket_id }}</div>
                                    <div class="text-zinc-400">{{ $tr->ticket->event->event_name ?? '' }}</div>
                                </td>
                                <td class="px-5 py-3 text-zinc-200">{{ $tr->sender->first_name ?? 'User' }} → {{ $tr->recipient_email }}</td>
                                <td class="px-5 py-3"><span class="px-2 py-0.5 rounded bg-white/10 uppercase font-mono text-[10px]">{{ $tr->status }}</span></td>
                                <td class="px-5 py-3 text-right">
                                    @if($tr->status === 'pending')
                                        <form action="{{ route('admin.ticket-transfers.cancel', $tr->id) }}" method="POST" onsubmit="return confirm('Cancel this transfer?')">@csrf<button class="text-red-400 hover:underline font-bold uppercase">Cancel</button></form>
                                    @else
                                        <span class="text-zinc-500 italic">{{ ucfirst($tr->status) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No ticket transfers yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($transfers, 'links'))<div class="p-4 border-t border-zinc-800">{{ $transfers->links() }}</div>@endif
        </div>
    @endif
</div>
@endsection
