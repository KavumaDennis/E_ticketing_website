@extends('layouts.admin')

@section('title', 'Places, Venue Claims & Daily Plans')

@section('content')
<div class="space-y-5">
    <div class="flex flex-wrap gap-2">
        <a href="{{ route('admin.places', ['tab' => 'places']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'places' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Places ({{ $counts['places'] }})</a>
        <a href="{{ route('admin.places', ['tab' => 'claims']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'claims' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Venue Claims ({{ $counts['pending_claims'] }} pending)</a>
        <a href="{{ route('admin.places', ['tab' => 'plans']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'plans' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Daily Plans ({{ $counts['plans'] }})</a>
    </div>

    @if($tab === 'places')
        {{-- ADD PLACE FORM --}}
        <form action="{{ route('admin.places.store') }}" method="POST" class="bg-green-400/10 border border-green-400/10 rounded-2xl p-5 space-y-3 text-xs">
            @csrf
            <h3 class="font-mono font-bold uppercase text-orange-400">Add New Place / Venue</h3>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                <input type="text" name="name" required placeholder="Place Name" class="p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                <input type="text" name="category" required placeholder="Category (Lounge, Club, Bar...)" class="p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                <input type="text" name="area" placeholder="Area (Kololo, Bugolobi...)" class="p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                <input type="text" name="address" placeholder="Street Address" class="p-2 rounded-xl bg-black/50 border border-white/15 text-white">
            </div>
            <div class="flex flex-wrap items-center gap-4">
                <input type="text" name="description" placeholder="Short description..." class="flex-1 min-w-[200px] p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                <label class="flex items-center gap-1.5 text-zinc-200"><input type="checkbox" name="trending" value="1"> Trending</label>
                <button class="px-5 py-2 rounded-lg bg-orange-400 text-black font-bold uppercase">Create Place</button>
            </div>
        </form>

        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Place Details (Editable)</th>
                            <th class="px-5 py-3.5">Stats</th>
                            <th class="px-5 py-3.5 text-right">Delete</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($places as $pl)
                            <tr>
                                <td class="px-5 py-3.5">
                                    <form action="{{ route('admin.places.update', $pl->id) }}" method="POST" class="flex flex-wrap items-center gap-2">
                                        @csrf @method('PUT')
                                        <input type="text" name="name" value="{{ $pl->name }}" class="p-1.5 rounded bg-black/50 border border-white/10 text-white font-semibold w-44">
                                        <input type="text" name="category" value="{{ $pl->category }}" class="p-1.5 rounded bg-black/50 border border-white/10 text-zinc-300 w-28">
                                        <input type="text" name="area" value="{{ $pl->area }}" placeholder="Area" class="p-1.5 rounded bg-black/50 border border-white/10 text-zinc-300 w-28">
                                        <label class="flex items-center gap-1 text-zinc-300"><input type="checkbox" name="trending" value="1" {{ $pl->trending ? 'checked' : '' }}> Trending</label>
                                        <label class="flex items-center gap-1 text-zinc-300"><input type="checkbox" name="claimed" value="1" {{ $pl->claimed ? 'checked' : '' }}> Claimed</label>
                                        <button class="px-2.5 py-1 rounded bg-orange-400 text-black font-bold uppercase text-[10px]">Save</button>
                                    </form>
                                </td>
                                <td class="px-5 py-3.5 font-mono text-zinc-400">{{ $pl->claims_count }} claims · {{ $pl->daily_plans_count }} plans</td>
                                <td class="px-5 py-3.5 text-right">
                                    <form action="{{ route('admin.places.delete', $pl->id) }}" method="POST" onsubmit="return confirm('Delete this place?')">@csrf @method('DELETE')<button class="text-red-400 hover:underline font-bold uppercase">Delete</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="px-6 py-10 text-center text-zinc-500">No places added yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($places, 'links'))<div class="p-4 border-t border-zinc-800">{{ $places->links() }}</div>@endif
        </div>
    @elseif($tab === 'claims')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Place & Claimant</th>
                            <th class="px-5 py-3.5">Business & Evidence</th>
                            <th class="px-5 py-3.5">Status</th>
                            <th class="px-5 py-3.5 text-right">Decision</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($claims as $cl)
                            <tr>
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white">{{ $cl->place->name ?? 'Place #'.$cl->place_id }}</div>
                                    <div class="text-zinc-400">{{ $cl->user->first_name ?? 'User' }} ({{ $cl->contact_email }})</div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <div class="text-orange-400">{{ $cl->business_name }}</div>
                                    <div class="text-zinc-400">{{ Str::limit($cl->evidence, 80) }}</div>
                                </td>
                                <td class="px-5 py-3.5"><span class="px-2 py-0.5 rounded bg-white/10 uppercase font-mono text-[10px]">{{ $cl->status }}</span></td>
                                <td class="px-5 py-3.5 text-right space-x-2">
                                    @if($cl->status === 'pending')
                                        <form action="{{ route('admin.venue-claims.decide', $cl->id) }}" method="POST" class="inline">@csrf <input type="hidden" name="status" value="approved"><button class="px-2.5 py-1 rounded bg-green-500/20 text-green-300 font-bold uppercase text-[10px]">Approve</button></form>
                                        <form action="{{ route('admin.venue-claims.decide', $cl->id) }}" method="POST" class="inline">@csrf <input type="hidden" name="status" value="rejected"><button class="px-2.5 py-1 rounded bg-red-500/20 text-red-300 font-bold uppercase text-[10px]">Reject</button></form>
                                    @endif
                                    <form action="{{ route('admin.venue-claims.delete', $cl->id) }}" method="POST" class="inline" onsubmit="return confirm('Delete claim?')">@csrf @method('DELETE')<button class="text-red-400 hover:underline font-bold uppercase text-[10px]">Delete</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No venue claims submitted.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($claims, 'links'))<div class="p-4 border-t border-zinc-800">{{ $claims->links() }}</div>@endif
        </div>
    @else
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Plan Title & Owner</th>
                            <th class="px-5 py-3.5">Linked Event / Place</th>
                            <th class="px-5 py-3.5">Visibility & Status</th>
                            <th class="px-5 py-3.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($plans as $plan)
                            <tr>
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white">{{ $plan->title }}</div>
                                    <div class="text-zinc-400">{{ $plan->user->first_name ?? 'User' }} · {{ $plan->starts_at ? \Carbon\Carbon::parse($plan->starts_at)->format('M d, H:i') : '' }}</div>
                                </td>
                                <td class="px-5 py-3.5 text-zinc-300">{{ $plan->event->event_name ?? ($plan->place->name ?? $plan->location ?? '—') }}</td>
                                <td class="px-5 py-3.5 font-mono text-zinc-400">{{ $plan->visibility }} · {{ $plan->hidden ? 'Hidden' : 'Visible' }}</td>
                                <td class="px-5 py-3.5 text-right space-x-2">
                                    <form action="{{ route('admin.daily-plans.toggle', $plan->id) }}" method="POST" class="inline">@csrf<button class="text-orange-400 hover:underline font-bold uppercase">{{ $plan->hidden ? 'Unhide' : 'Hide' }}</button></form>
                                    <form action="{{ route('admin.daily-plans.delete', $plan->id) }}" method="POST" class="inline" onsubmit="return confirm('Delete plan?')">@csrf @method('DELETE')<button class="text-red-400 hover:underline font-bold uppercase">Delete</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No daily plans created yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($plans, 'links'))<div class="p-4 border-t border-zinc-800">{{ $plans->links() }}</div>@endif
        </div>
    @endif
</div>
@endsection
