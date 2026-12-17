@extends('layouts.admin')

@section('title', 'Manage Events')

@section('content')
<div class="space-y-4">
    <form method="GET" action="{{ route('admin.events') }}" class="bg-green-400/10 border border-green-400/10 rounded-2xl p-4 flex flex-wrap gap-3 items-center">
        <input type="text" name="search" value="{{ request('search') }}" placeholder="Search event name, venue, location, city..."
            class="flex-1 min-w-[220px] px-3.5 py-2 rounded-xl bg-black/50 border border-white/15 text-sm text-white placeholder-zinc-500">
        <select name="category" class="px-3.5 py-2 rounded-xl bg-black/50 border border-white/15 text-sm text-zinc-200">
            <option value="">All Categories</option>
            @foreach($categories as $cat)
                <option value="{{ $cat }}" {{ request('category') === $cat ? 'selected' : '' }}>{{ $cat }}</option>
            @endforeach
        </select>
        <select name="filter" class="px-3.5 py-2 rounded-xl bg-black/50 border border-white/15 text-sm text-zinc-200">
            <option value="">All Events</option>
            <option value="upcoming" {{ request('filter') === 'upcoming' ? 'selected' : '' }}>Upcoming</option>
            <option value="past" {{ request('filter') === 'past' ? 'selected' : '' }}>Past</option>
            <option value="boosted" {{ request('filter') === 'boosted' ? 'selected' : '' }}>Boosted Only</option>
        </select>
        <button class="px-5 py-2 rounded-lg bg-orange-400 text-black font-bold text-xs uppercase">Filter</button>
        @if(request()->hasAny(['search', 'category', 'filter']))
            <a href="{{ route('admin.events') }}" class="px-3 py-2 text-xs text-zinc-400 hover:text-white">Reset</a>
        @endif
    </form>

    <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-orange-400 text-black/90 font-mono text-xs uppercase font-medium">
                    <tr>
                        <th class="px-5 py-3.5">Event</th>
                        <th class="px-5 py-3.5">Organizer</th>
                        <th class="px-5 py-3.5">Date & Venue</th>
                        <th class="px-5 py-3.5">Pricing & Stats</th>
                        <th class="px-5 py-3.5">Boost</th>
                        <th class="px-5 py-3.5 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-800">
                    @forelse($events as $event)
                        <tr class="hover:bg-zinc-800/50 transition-colors">
                            <td class="px-5 py-3.5">
                                <div class="flex items-center gap-3">
                                    <img src="{{ $event->first_media_url }}" class="w-12 h-12 rounded-xl object-cover bg-zinc-800 shrink-0">
                                    <div class="min-w-0">
                                        <a href="{{ route('admin.events.show', $event->id) }}" class="font-semibold text-white hover:text-orange-400 transition block truncate max-w-[230px]">{{ $event->event_name }}</a>
                                        <div class="text-[11px] text-zinc-400">{{ $event->category }} · #{{ $event->id }}</div>
                                    </div>
                                </div>
                            </td>
                            <td class="px-5 py-3.5 text-xs">
                                @if($event->organizer)
                                    <a href="{{ route('admin.organizers.edit', $event->organizer->id) }}" class="text-orange-400/90 font-semibold hover:underline">{{ $event->organizer->business_name }}</a>
                                @else
                                    <span class="text-zinc-500">Unknown</span>
                                @endif
                            </td>
                            <td class="px-5 py-3.5 text-xs text-zinc-300">
                                <div class="font-semibold">{{ $event->event_date ? $event->event_date->format('M d, Y') : 'TBD' }} <span class="text-zinc-500">{{ $event->start_time }}</span></div>
                                <div class="text-zinc-400 truncate max-w-[200px]">{{ $event->venue }} {{ $event->city ? '· '.$event->city : '' }}</div>
                            </td>
                            <td class="px-5 py-3.5 text-xs font-mono text-zinc-300">
                                <div>{{ $event->regular_price > 0 ? 'UGX '.number_format($event->regular_price) : 'Free' }}</div>
                                <div class="text-[11px] text-zinc-500">{{ $event->tickets_count }} tix · {{ $event->likes_count }} likes · {{ $event->comments_count }} cmt</div>
                            </td>
                            <td class="px-5 py-3.5">
                                <form action="{{ route('admin.events.toggle-boost', $event->id) }}" method="POST">
                                    @csrf
                                    <button class="px-2.5 py-1 rounded-lg text-[10px] font-bold uppercase border transition {{ $event->is_boosted ? 'bg-orange-400 text-black border-orange-400' : 'bg-zinc-900 text-zinc-400 border-zinc-700 hover:border-orange-400/50' }}">
                                        {{ $event->is_boosted ? '⚡ Boosted' : 'Boost' }}
                                    </button>
                                </form>
                            </td>
                            <td class="px-5 py-3.5 text-right whitespace-nowrap space-x-3">
                                <a href="{{ route('admin.events.show', $event->id) }}" class="text-orange-400 hover:text-orange-300 text-xs font-bold uppercase">View</a>
                                <a href="{{ route('admin.events.edit', $event->id) }}" class="text-blue-400 hover:text-blue-300 text-xs font-bold uppercase">Edit</a>
                                <form action="{{ route('admin.events.delete', $event->id) }}" method="POST" onsubmit="return confirm('Permanently delete this event?')" class="inline">
                                    @csrf @method('DELETE')
                                    <button class="text-red-400 hover:text-red-300 text-xs font-bold uppercase">Delete</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-6 py-10 text-center text-zinc-500">No events found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="p-4 border-t border-zinc-800">{{ $events->links() }}</div>
    </div>
</div>
@endsection
