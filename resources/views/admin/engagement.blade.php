@extends('layouts.admin')

@section('title', 'Vibe Map Flash Drops, Daily Polls & Crowd Prompts')

@section('content')
<div class="space-y-5">
    <div class="flex flex-wrap gap-2">
        <a href="{{ route('admin.engagement', ['tab' => 'drops']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'drops' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Flash Drops ({{ $counts['drops'] }})</a>
        <a href="{{ route('admin.engagement', ['tab' => 'polls']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'polls' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Vibe Polls ({{ $counts['polls'] }})</a>
        <a href="{{ route('admin.engagement', ['tab' => 'prompts']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'prompts' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Crowd Prompts ({{ $counts['prompts'] }})</a>
    </div>

    @if($tab === 'drops')
        <form action="{{ route('admin.engagement.drops.store') }}" method="POST" class="bg-green-400/10 border border-green-400/10 rounded-2xl p-5 space-y-3 text-xs">
            @csrf
            <h3 class="font-mono font-bold uppercase text-orange-400">Launch Official Vibe Flash Drop</h3>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                <select name="event_id" required class="p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                    <option value="">Select Event...</option>
                    @foreach($events as $ev)
                        <option value="{{ $ev->id }}">{{ $ev->event_name }}</option>
                    @endforeach
                </select>
                <input type="text" name="title" required placeholder="Drop Title (e.g. 20% Off VIP Flash)" class="p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                <input type="text" name="perk_type" value="discount" required placeholder="Perk Type (discount, vip_upgrade)" class="p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                <input type="datetime-local" name="expires_at" required class="p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                <input type="number" name="discount_percent" value="15" min="0" max="100" required placeholder="Discount %" class="p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                <input type="number" name="max_claims" value="50" min="1" required placeholder="Max Claims" class="p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                <input type="number" step="0.5" name="radius_km" value="10" min="0.5" required placeholder="Radius KM" class="p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                <button class="px-5 py-2 rounded-lg bg-orange-400 text-black font-bold uppercase">Launch Drop</button>
            </div>
        </form>

        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Flash Drop & Event</th>
                            <th class="px-5 py-3.5">Perk & Claims</th>
                            <th class="px-5 py-3.5">Status</th>
                            <th class="px-5 py-3.5 text-right">Delete</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($flashDrops as $fd)
                            <tr>
                                <td class="px-5 py-3.5"><div class="font-bold text-white">{{ $fd->title }}</div><div class="text-orange-400/90">{{ $fd->event->event_name ?? 'Event #'.$fd->event_id }}</div></td>
                                <td class="px-5 py-3.5 font-mono text-zinc-300">{{ $fd->perk_type }} ({{ $fd->discount_percent }}%) · {{ $fd->claims_count }}/{{ $fd->max_claims }} · {{ $fd->radius_km }}km</td>
                                <td class="px-5 py-3.5">
                                    <form action="{{ route('admin.engagement.drops.status', $fd->id) }}" method="POST" class="flex items-center gap-1.5">
                                        @csrf
                                        <select name="status" class="p-1 rounded bg-black/50 border border-white/15 text-white">
                                            @foreach(['active','ended','exhausted'] as $st)
                                                <option value="{{ $st }}" {{ $fd->status === $st ? 'selected' : '' }}>{{ ucfirst($st) }}</option>
                                            @endforeach
                                        </select>
                                        <button class="px-2 py-1 rounded bg-orange-400 text-black font-bold uppercase text-[10px]">Set</button>
                                    </form>
                                </td>
                                <td class="px-5 py-3.5 text-right">
                                    <form action="{{ route('admin.engagement.drops.delete', $fd->id) }}" method="POST" onsubmit="return confirm('Delete flash drop?')">@csrf @method('DELETE')<button class="text-red-400 hover:underline font-bold uppercase">Delete</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No flash drops yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($flashDrops, 'links'))<div class="p-4 border-t border-zinc-800">{{ $flashDrops->links() }}</div>@endif
        </div>
    @elseif($tab === 'polls')
        <form action="{{ route('admin.engagement.polls.store') }}" method="POST" class="bg-green-400/10 border border-green-400/10 rounded-2xl p-5 space-y-3 text-xs">
            @csrf
            <h3 class="font-mono font-bold uppercase text-orange-400">Publish Official Daily Vibe Poll</h3>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                <input type="text" name="question" required placeholder="Poll question (e.g. Where's the move tonight?)" class="md:col-span-2 p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
                <div class="flex gap-2">
                    <input type="text" name="city" value="Kampala" placeholder="City" class="flex-1 p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
                    <input type="number" name="expires_hours" value="24" min="1" max="720" title="Hours" class="w-20 p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
                </div>
            </div>
            <div class="flex flex-wrap gap-3 items-end">
                <textarea name="options_text" rows="3" required placeholder="Enter 2–6 poll options, one per line..." class="flex-1 min-w-[260px] p-2.5 rounded-xl bg-black/50 border border-white/15 text-white"></textarea>
                <button class="px-6 py-2.5 rounded-lg bg-orange-400 text-black font-bold uppercase">Publish Poll</button>
            </div>
        </form>

        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Question & Options</th>
                            <th class="px-5 py-3.5">City & Votes</th>
                            <th class="px-5 py-3.5">Status</th>
                            <th class="px-5 py-3.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($polls as $poll)
                            <tr>
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white">{{ $poll->question }}</div>
                                    <div class="text-zinc-400 mt-1">{{ $poll->options->pluck('label')->join(' · ') }}</div>
                                </td>
                                <td class="px-5 py-3.5 font-mono text-zinc-300">{{ $poll->city ?: 'Global' }} · {{ $poll->votes_count }} votes</td>
                                <td class="px-5 py-3.5"><span class="px-2 py-0.5 rounded bg-white/10 uppercase font-mono text-[10px]">{{ $poll->status }}</span></td>
                                <td class="px-5 py-3.5 text-right space-x-2">
                                    <form action="{{ route('admin.engagement.polls.toggle', $poll->id) }}" method="POST" class="inline">@csrf<button class="text-orange-400 hover:underline font-bold uppercase">{{ $poll->status === 'closed' ? 'Reopen' : 'Close' }}</button></form>
                                    <form action="{{ route('admin.engagement.polls.delete', $poll->id) }}" method="POST" class="inline" onsubmit="return confirm('Delete poll?')">@csrf @method('DELETE')<button class="text-red-400 hover:underline font-bold uppercase">Delete</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No vibe polls yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($polls, 'links'))<div class="p-4 border-t border-zinc-800">{{ $polls->links() }}</div>@endif
        </div>
    @else
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Prompt & Event</th>
                            <th class="px-5 py-3.5">Author & Zone</th>
                            <th class="px-5 py-3.5">Reactions</th>
                            <th class="px-5 py-3.5 text-right">Delete</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($prompts as $pr)
                            <tr>
                                <td class="px-5 py-3.5"><div class="font-bold text-white">{{ $pr->body }}</div><div class="text-orange-400/90">{{ $pr->event->event_name ?? 'Event #'.$pr->event_id }}</div></td>
                                <td class="px-5 py-3.5 text-zinc-300">{{ $pr->user->first_name ?? 'User' }} · {{ $pr->zone_label ?: 'General' }}</td>
                                <td class="px-5 py-3.5 font-mono text-zinc-300">🔥 {{ $pr->fire_count }} · 🧊 {{ $pr->ice_count }}</td>
                                <td class="px-5 py-3.5 text-right">
                                    <form action="{{ route('admin.engagement.prompts.delete', $pr->id) }}" method="POST" onsubmit="return confirm('Delete crowd prompt?')">@csrf @method('DELETE')<button class="text-red-400 hover:underline font-bold uppercase">Delete</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No crowd prompts yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($prompts, 'links'))<div class="p-4 border-t border-zinc-800">{{ $prompts->links() }}</div>@endif
        </div>
    @endif
</div>
@endsection
