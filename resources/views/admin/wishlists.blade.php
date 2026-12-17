@extends('layouts.admin')

@section('title', 'Wishlists, Ticket Gifts & Chip-In Pools')

@section('content')
<div class="space-y-5">
    <div class="flex flex-wrap gap-2">
        <a href="{{ route('admin.wishlists', ['tab' => 'items']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'items' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Wishlist Items ({{ $counts['items'] }})</a>
        <a href="{{ route('admin.wishlists', ['tab' => 'gifts']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'gifts' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Gift Orders ({{ $counts['gifts'] }})</a>
        <a href="{{ route('admin.wishlists', ['tab' => 'pools']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'pools' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Chip-In Pools ({{ $counts['pools'] }})</a>
    </div>

    @if($tab === 'items')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">User & Event</th>
                            <th class="px-5 py-3.5">Ticket & Fulfillment</th>
                            <th class="px-5 py-3.5">Visibility & Note</th>
                            <th class="px-5 py-3.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($items as $w)
                            <tr>
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white">{{ $w->user->first_name ?? 'User' }} {{ $w->user->last_name ?? '' }}</div>
                                    <div class="text-orange-400/90">{{ $w->event->event_name ?? 'Event #'.$w->event_id }}</div>
                                </td>
                                <td class="px-5 py-3.5 font-mono text-zinc-300">{{ strtoupper($w->preferred_ticket_type) }} · {{ $w->fulfilled_quantity }}/{{ $w->desired_quantity }} ({{ $w->status }})</td>
                                <td class="px-5 py-3.5 text-zinc-400">{{ $w->visibility }} · {{ Str::limit($w->note ?: '—', 50) }}</td>
                                <td class="px-5 py-3.5 text-right">
                                    <form action="{{ route('admin.wishlists.items.delete', $w->id) }}" method="POST" onsubmit="return confirm('Delete wishlist item?')">@csrf @method('DELETE')<button class="text-red-400 hover:underline font-bold uppercase">Delete</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No wishlist items yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($items, 'links'))<div class="p-4 border-t border-zinc-800">{{ $items->links() }}</div>@endif
        </div>
    @elseif($tab === 'gifts')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Gifter → Recipient</th>
                            <th class="px-5 py-3.5">Total & Currency</th>
                            <th class="px-5 py-3.5">Status & Ref</th>
                            <th class="px-5 py-3.5">Date</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($gifts as $g)
                            <tr>
                                <td class="px-5 py-3.5 text-white">
                                    {{ $g->gifter->first_name ?? 'User' }} → {{ $g->recipient->first_name ?? 'User' }}
                                    @if($g->is_anonymous)<span class="text-[10px] text-zinc-400">(Anonymous)</span>@endif
                                </td>
                                <td class="px-5 py-3.5 font-mono text-green-400">{{ $g->currency }} {{ number_format($g->total) }} <span class="text-zinc-500">(+{{ $g->tokens_awarded }} pts)</span></td>
                                <td class="px-5 py-3.5"><span class="px-2 py-0.5 rounded bg-white/10 uppercase font-mono text-[10px]">{{ $g->status }}</span> <span class="text-zinc-500 ml-1">{{ $g->flw_ref ?: $g->external_id }}</span></td>
                                <td class="px-5 py-3.5 text-zinc-400">{{ $g->created_at->format('M d, Y H:i') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No ticket gift orders yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($gifts, 'links'))<div class="p-4 border-t border-zinc-800">{{ $gifts->links() }}</div>@endif
        </div>
    @else
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Recipient & Event</th>
                            <th class="px-5 py-3.5">Raised / Target</th>
                            <th class="px-5 py-3.5">Status Control</th>
                            <th class="px-5 py-3.5 text-right">Delete</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($pools as $pool)
                            <tr>
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white">{{ $pool->recipient->first_name ?? 'User' }} — {{ $pool->occasion_label ?: 'Gift Pool' }}</div>
                                    <div class="text-orange-400/90">{{ $pool->event->event_name ?? 'Event #'.$pool->event_id }} · {{ $pool->contributions_count }} contributors</div>
                                </td>
                                <td class="px-5 py-3.5 font-mono text-green-400">{{ $pool->currency }} {{ number_format($pool->raised_amount) }} / {{ number_format($pool->target_amount) }}</td>
                                <td class="px-5 py-3.5">
                                    <form action="{{ route('admin.wishlists.pools.status', $pool->id) }}" method="POST" class="flex items-center gap-1.5">
                                        @csrf
                                        <select name="status" class="p-1 rounded bg-black/50 border border-white/15 text-white">
                                            @foreach(['open','funded','expired'] as $st)
                                                <option value="{{ $st }}" {{ $pool->status === $st ? 'selected' : '' }}>{{ ucfirst($st) }}</option>
                                            @endforeach
                                        </select>
                                        <button class="px-2 py-1 rounded bg-orange-400 text-black font-bold uppercase text-[10px]">Set</button>
                                    </form>
                                </td>
                                <td class="px-5 py-3.5 text-right">
                                    <form action="{{ route('admin.wishlists.pools.delete', $pool->id) }}" method="POST" onsubmit="return confirm('Delete gift pool?')">@csrf @method('DELETE')<button class="text-red-400 hover:underline font-bold uppercase">Delete</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No chip-in gift pools yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($pools, 'links'))<div class="p-4 border-t border-zinc-800">{{ $pools->links() }}</div>@endif
        </div>
    @endif
</div>
@endsection
