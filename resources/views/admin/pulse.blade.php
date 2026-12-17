@extends('layouts.admin')

@section('title', 'PULSE Live & Moments Control')

@section('content')
<div class="space-y-5">
    {{-- TABS --}}
    <div class="flex flex-wrap gap-2">
        <a href="{{ route('admin.pulse', ['tab' => 'streams']) }}"
            class="px-4 py-2 rounded-lg text-xs font-bold uppercase border transition {{ $tab === 'streams' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15 hover:border-orange-400/50' }}">
            Livestreams ({{ $counts['live_streams'] }} live / {{ $counts['total_streams'] }})
        </a>
        <a href="{{ route('admin.pulse', ['tab' => 'moments']) }}"
            class="px-4 py-2 rounded-lg text-xs font-bold uppercase border transition {{ $tab === 'moments' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15 hover:border-orange-400/50' }}">
            PULSE Moments ({{ $counts['moments'] }})
        </a>
        <a href="{{ route('admin.pulse', ['tab' => 'reports']) }}"
            class="px-4 py-2 rounded-lg text-xs font-bold uppercase border transition {{ $tab === 'reports' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15 hover:border-orange-400/50' }}">
            Moderation Reports ({{ $counts['open_reports'] }} open)
        </a>
    </div>

    @if($tab === 'streams')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-orange-400 text-black font-mono text-xs uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Stream & Event</th>
                            <th class="px-5 py-3.5">Broadcaster</th>
                            <th class="px-5 py-3.5">Status</th>
                            <th class="px-5 py-3.5">Metrics</th>
                            <th class="px-5 py-3.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800 text-xs">
                        @forelse($streams as $s)
                            <tr class="hover:bg-zinc-800/40">
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white">{{ $s->title ?: 'Untitled Live' }}</div>
                                    <div class="text-zinc-400">{{ $s->event->event_name ?? 'Event #'.$s->event_id }}</div>
                                    <div class="text-[10px] font-mono text-zinc-500">Room: {{ $s->provider_room_name }}</div>
                                </td>
                                <td class="px-5 py-3.5 text-zinc-300">{{ $s->user->first_name ?? 'User' }} {{ $s->user->last_name ?? '' }}</td>
                                <td class="px-5 py-3.5 space-y-1">
                                    <span class="px-2 py-0.5 rounded uppercase font-bold text-[10px] {{ $s->status === 'active' ? 'bg-red-500/20 text-red-400 border border-red-500/40' : 'bg-zinc-800 text-zinc-400' }}">{{ $s->status }}</span>
                                    <div class="text-[10px] text-zinc-400">Mod: {{ $s->moderation_status }} {{ $s->is_sensitive ? '· 18+' : '' }}</div>
                                </td>
                                <td class="px-5 py-3.5 font-mono text-zinc-300">
                                    {{ $s->viewer_count }} live · peak {{ $s->peak_viewer_count }} · {{ $s->reactions_count }} reacts
                                </td>
                                <td class="px-5 py-3.5 text-right whitespace-nowrap space-x-2">
                                    @if($s->status === 'active' && $s->moderation_status !== 'terminated')
                                        <form action="{{ route('admin.pulse.streams.terminate', $s->id) }}" method="POST" class="inline" onsubmit="return confirm('Immediately terminate this live stream?')">
                                            @csrf
                                            <button class="px-2.5 py-1 rounded bg-red-500/20 text-red-300 border border-red-500/40 font-bold uppercase text-[10px]">Kill Live</button>
                                        </form>
                                    @endif
                                    <form action="{{ route('admin.pulse.streams.flag', $s->id) }}" method="POST" class="inline">
                                        @csrf
                                        <button class="text-orange-400 hover:underline uppercase font-bold text-[10px]">{{ $s->is_sensitive ? 'Unflag 18+' : 'Flag 18+' }}</button>
                                    </form>
                                    <form action="{{ route('admin.pulse.streams.delete', $s->id) }}" method="POST" class="inline" onsubmit="return confirm('Delete stream record?')">
                                        @csrf @method('DELETE')
                                        <button class="text-red-400 hover:underline uppercase font-bold text-[10px]">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-6 py-10 text-center text-zinc-500">No PULSE livestreams yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($streams, 'links'))<div class="p-4 border-t border-zinc-800">{{ $streams->links() }}</div>@endif
        </div>
    @elseif($tab === 'moments')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-orange-400 text-black font-mono text-xs uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Moment</th>
                            <th class="px-5 py-3.5">Event & Author</th>
                            <th class="px-5 py-3.5">Engagement</th>
                            <th class="px-5 py-3.5">Moderation</th>
                            <th class="px-5 py-3.5 text-right">Delete</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800 text-xs">
                        @forelse($moments as $m)
                            <tr class="hover:bg-zinc-800/40">
                                <td class="px-5 py-3.5">
                                    <div class="font-semibold text-white">{{ Str::limit($m->caption ?: 'No caption', 60) }}</div>
                                    <div class="text-[11px] text-zinc-500 uppercase font-mono">{{ $m->media_type }} · {{ $m->created_at->diffForHumans() }}</div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <div class="text-orange-400/90">{{ $m->event->event_name ?? 'Event #'.$m->event_id }}</div>
                                    <div class="text-zinc-400">{{ $m->user->first_name ?? 'User' }} {{ $m->user->last_name ?? '' }}</div>
                                </td>
                                <td class="px-5 py-3.5 font-mono text-zinc-300">
                                    {{ $m->views_count }} views · {{ $m->likes_count }} likes · {{ $m->comments_count }} cmt
                                </td>
                                <td class="px-5 py-3.5">
                                    <form action="{{ route('admin.pulse.moments.moderate', $m->id) }}" method="POST" class="flex items-center gap-1.5">
                                        @csrf
                                        <select name="moderation_status" class="p-1 rounded bg-black/60 border border-white/15 text-[11px] text-white">
                                            @foreach(['approved','flagged','removed'] as $st)
                                                <option value="{{ $st }}" {{ $m->moderation_status === $st ? 'selected' : '' }}>{{ ucfirst($st) }}</option>
                                            @endforeach
                                        </select>
                                        <button class="px-2 py-1 rounded bg-orange-400 text-black font-bold text-[10px] uppercase">Apply</button>
                                    </form>
                                </td>
                                <td class="px-5 py-3.5 text-right">
                                    <form action="{{ route('admin.pulse.moments.delete', $m->id) }}" method="POST" onsubmit="return confirm('Delete this PULSE moment?')">
                                        @csrf @method('DELETE')
                                        <button class="text-red-400 hover:underline font-bold uppercase text-[10px]">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-6 py-10 text-center text-zinc-500">No PULSE moments yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($moments, 'links'))<div class="p-4 border-t border-zinc-800">{{ $moments->links() }}</div>@endif
        </div>
    @else
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-orange-400 text-black font-mono text-xs uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Target</th>
                            <th class="px-5 py-3.5">Reason & Details</th>
                            <th class="px-5 py-3.5">Reporter</th>
                            <th class="px-5 py-3.5">Status</th>
                            <th class="px-5 py-3.5 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800 text-xs">
                        @forelse($reports as $r)
                            <tr class="hover:bg-zinc-800/40">
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white uppercase font-mono">{{ $r->reportable_type }} #{{ $r->reportable_id }}</div>
                                    <div class="text-zinc-400">{{ $r->event->event_name ?? 'Event #'.$r->event_id }}</div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <div class="text-orange-400 font-semibold">{{ $r->reason }}</div>
                                    <div class="text-zinc-400">{{ $r->details ?: '—' }}</div>
                                </td>
                                <td class="px-5 py-3.5 text-zinc-300">{{ $r->reporter->first_name ?? 'User' }}</td>
                                <td class="px-5 py-3.5"><span class="px-2 py-0.5 rounded bg-white/10 uppercase text-[10px]">{{ $r->status }}</span></td>
                                <td class="px-5 py-3.5 text-right space-x-2">
                                    @if($r->status === 'open')
                                        <form action="{{ route('admin.pulse.reports.resolve', $r->id) }}" method="POST" class="inline">
                                            @csrf <input type="hidden" name="status" value="resolved">
                                            <button class="px-2.5 py-1 rounded bg-green-500/20 text-green-300 font-bold uppercase text-[10px]">Resolve</button>
                                        </form>
                                        <form action="{{ route('admin.pulse.reports.resolve', $r->id) }}" method="POST" class="inline">
                                            @csrf <input type="hidden" name="status" value="dismissed">
                                            <button class="px-2.5 py-1 rounded bg-zinc-800 text-zinc-300 font-bold uppercase text-[10px]">Dismiss</button>
                                        </form>
                                    @else
                                        <span class="text-zinc-500 italic">Reviewed</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-6 py-10 text-center text-zinc-500">No PULSE reports submitted.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($reports, 'links'))<div class="p-4 border-t border-zinc-800">{{ $reports->links() }}</div>@endif
        </div>
    @endif
</div>
@endsection
