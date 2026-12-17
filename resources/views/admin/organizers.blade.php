@extends('layouts.admin')

@section('title', 'Manage Organizers')

@section('content')
<div class="space-y-4">
    <form method="GET" action="{{ route('admin.organizers') }}" class="bg-green-400/10 border border-green-400/10 rounded-2xl p-4 flex flex-wrap gap-3 items-center">
        <input type="text" name="search" value="{{ request('search') }}" placeholder="Search business name, email, phone..."
            class="flex-1 min-w-[220px] px-3.5 py-2 rounded-xl bg-black/50 border border-white/15 text-sm text-white placeholder-zinc-500">
        <select name="tier" class="px-3.5 py-2 rounded-xl bg-black/50 border border-white/15 text-sm text-zinc-200">
            <option value="">All Tiers</option>
            <option value="free" {{ request('tier') === 'free' ? 'selected' : '' }}>Free</option>
            <option value="pro" {{ request('tier') === 'pro' ? 'selected' : '' }}>Pro</option>
            <option value="elite" {{ request('tier') === 'elite' ? 'selected' : '' }}>Elite</option>
        </select>
        <select name="verified" class="px-3.5 py-2 rounded-xl bg-black/50 border border-white/15 text-sm text-zinc-200">
            <option value="">All Verification</option>
            <option value="1" {{ request('verified') === '1' ? 'selected' : '' }}>Verified Only</option>
            <option value="0" {{ request('verified') === '0' ? 'selected' : '' }}>Unverified Only</option>
        </select>
        <button class="px-5 py-2 rounded-lg bg-orange-400 text-black font-bold text-xs uppercase">Filter</button>
        @if(request()->hasAny(['search', 'tier', 'verified']))
            <a href="{{ route('admin.organizers') }}" class="px-3 py-2 text-xs text-zinc-400 hover:text-white">Reset</a>
        @endif
    </form>

    <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-orange-400 text-black/90 font-mono text-xs uppercase font-medium">
                    <tr>
                        <th class="px-5 py-3.5">Organizer</th>
                        <th class="px-5 py-3.5">Owner</th>
                        <th class="px-5 py-3.5">Tier & Payout</th>
                        <th class="px-5 py-3.5">Metrics</th>
                        <th class="px-5 py-3.5">Verification</th>
                        <th class="px-5 py-3.5 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-800">
                    @forelse($organizers as $org)
                        <tr class="hover:bg-zinc-800/50 transition-colors">
                            <td class="px-5 py-3.5">
                                <div class="flex items-center gap-3">
                                    <img src="{{ $org->organizer_image ? asset('storage/'.$org->organizer_image) : asset('default.png') }}" class="w-10 h-10 rounded-xl object-cover bg-zinc-800">
                                    <div>
                                        <div class="font-semibold text-white">{{ $org->business_name }}</div>
                                        <div class="text-xs text-zinc-400">{{ $org->business_email }}</div>
                                    </div>
                                </div>
                            </td>
                            <td class="px-5 py-3.5 text-xs text-zinc-300">
                                @if($org->user)
                                    <a href="{{ route('admin.users.show', $org->user->id) }}" class="hover:text-orange-400">{{ $org->user->first_name }} {{ $org->user->last_name }}</a>
                                @else
                                    <span class="text-zinc-500">Unlinked</span>
                                @endif
                            </td>
                            <td class="px-5 py-3.5 text-xs">
                                <span class="px-2 py-0.5 rounded bg-orange-400/15 text-orange-400 uppercase font-mono font-bold">{{ $org->tier ?? 'free' }}</span>
                                <div class="text-zinc-500 mt-1 capitalize">{{ $org->payout_frequency ?? 'weekly' }} payout</div>
                            </td>
                            <td class="px-5 py-3.5 text-xs text-zinc-300 font-mono">
                                {{ $org->events_count }} events · {{ $org->followers_count }} followers · {{ $org->members_count }} team
                            </td>
                            <td class="px-5 py-3.5">
                                <form action="{{ route('admin.organizers.verify', $org->id) }}" method="POST">
                                    @csrf
                                    <button class="px-2.5 py-1 text-[11px] font-bold rounded-lg border transition {{ $org->is_verified ? 'bg-green-500/15 text-green-400 border-green-500/30 hover:bg-red-500/15 hover:text-red-300' : 'bg-zinc-800 text-zinc-400 border-zinc-700 hover:bg-green-500/15 hover:text-green-400' }}">
                                        {{ $org->is_verified ? '✓ Verified' : 'Verify Now' }}
                                    </button>
                                </form>
                            </td>
                            <td class="px-5 py-3.5 text-right whitespace-nowrap space-x-3">
                                <a href="{{ route('admin.organizers.edit', $org->id) }}" class="text-orange-400 hover:text-orange-300 text-xs font-bold uppercase">Full Settings</a>
                                <a href="{{ route('admin.organizers.analytics', $org->id) }}" class="text-purple-400 hover:text-purple-300 text-xs font-bold uppercase">Analytics</a>
                                <form action="{{ route('admin.organizers.delete', $org->id) }}" method="POST" onsubmit="return confirm('Delete this organizer? This will delete all their events!')" class="inline">
                                    @csrf @method('DELETE')
                                    <button class="text-red-400 hover:text-red-300 text-xs font-bold uppercase">Delete</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-6 py-10 text-center text-zinc-500">No organizers found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="p-4 border-t border-zinc-800">{{ $organizers->links() }}</div>
    </div>
</div>
@endsection
