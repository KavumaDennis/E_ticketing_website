@extends('layouts.admin')

@section('title', 'Event Match Oversight')

@section('content')
<div class="space-y-5">
    <div class="flex flex-wrap gap-2">
        <a href="{{ route('admin.matches', ['tab' => 'matches']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'matches' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Matches ({{ $counts['matches'] }})</a>
        <a href="{{ route('admin.matches', ['tab' => 'requests']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'requests' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Requests ({{ $counts['requests'] }} · {{ $counts['reported_requests'] }} reported)</a>
        <a href="{{ route('admin.matches', ['tab' => 'groups']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'groups' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Matching Groups ({{ $counts['groups'] }})</a>
    </div>

    @if($tab === 'matches')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Event & Kind</th>
                            <th class="px-5 py-3.5">Participants</th>
                            <th class="px-5 py-3.5">Status & Meeting Point</th>
                            <th class="px-5 py-3.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($matches as $m)
                            <tr class="hover:bg-zinc-800/40">
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white">{{ $m->event->event_name ?? 'Event #'.$m->event_id }}</div>
                                    <div class="text-zinc-500 uppercase font-mono">{{ $m->kind }} · {{ $m->created_at->diffForHumans() }}</div>
                                </td>
                                <td class="px-5 py-3.5 text-zinc-200">
                                    {{ $m->requester->first_name ?? 'User' }} ↔ {{ $m->recipient->first_name ?? ($m->group->name ?? 'Group') }}
                                </td>
                                <td class="px-5 py-3.5">
                                    <span class="px-2 py-0.5 rounded bg-white/10 uppercase font-mono text-[10px]">{{ $m->status }}</span>
                                    @if($m->meeting_point_name)<div class="text-zinc-400 mt-1">📍 {{ $m->meeting_point_name }}</div>@endif
                                </td>
                                <td class="px-5 py-3.5 text-right space-x-2">
                                    @if($m->status !== 'ended')
                                        <form action="{{ route('admin.matches.end', $m->id) }}" method="POST" class="inline">@csrf<button class="text-orange-400 hover:underline font-bold uppercase">End</button></form>
                                    @endif
                                    <form action="{{ route('admin.matches.delete', $m->id) }}" method="POST" class="inline" onsubmit="return confirm('Delete this match?')">@csrf @method('DELETE')<button class="text-red-400 hover:underline font-bold uppercase">Delete</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No matches found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($matches, 'links'))<div class="p-4 border-t border-zinc-800">{{ $matches->links() }}</div>@endif
        </div>
    @elseif($tab === 'requests')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">From → To</th>
                            <th class="px-5 py-3.5">Event & Intro</th>
                            <th class="px-5 py-3.5">Status / Report</th>
                            <th class="px-5 py-3.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($requests as $req)
                            <tr class="{{ $req->reported ? 'bg-red-500/10' : 'hover:bg-zinc-800/40' }}">
                                <td class="px-5 py-3.5 text-white font-semibold">{{ $req->requester->first_name ?? 'User' }} → {{ $req->recipient->first_name ?? 'Group' }}</td>
                                <td class="px-5 py-3.5">
                                    <div class="text-orange-400/90">{{ $req->event->event_name ?? 'Event #'.$req->event_id }}</div>
                                    <div class="text-zinc-400">{{ Str::limit($req->intro, 60) }}</div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <span class="px-2 py-0.5 rounded bg-white/10 uppercase font-mono text-[10px]">{{ $req->status }}</span>
                                    @if($req->reported)
                                        <div class="text-red-400 font-bold mt-1">⚠ Reported: {{ $req->report_reason ?: 'Flagged' }}</div>
                                    @endif
                                </td>
                                <td class="px-5 py-3.5 text-right space-x-2">
                                    @if($req->reported)
                                        <form action="{{ route('admin.match-requests.dismiss', $req->id) }}" method="POST" class="inline">@csrf<button class="text-green-400 hover:underline font-bold uppercase">Clear Report</button></form>
                                    @endif
                                    <form action="{{ route('admin.match-requests.delete', $req->id) }}" method="POST" class="inline" onsubmit="return confirm('Delete request?')">@csrf @method('DELETE')<button class="text-red-400 hover:underline font-bold uppercase">Delete</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No match requests yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($requests, 'links'))<div class="p-4 border-t border-zinc-800">{{ $requests->links() }}</div>@endif
        </div>
    @else
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Group Name & Event</th>
                            <th class="px-5 py-3.5">Creator & Members</th>
                            <th class="px-5 py-3.5">Status</th>
                            <th class="px-5 py-3.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($groups as $g)
                            <tr>
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white">{{ $g->name }}</div>
                                    <div class="text-zinc-400">{{ $g->event->event_name ?? 'Event #'.$g->event_id }}</div>
                                </td>
                                <td class="px-5 py-3.5 text-zinc-300">{{ $g->creator->first_name ?? 'User' }} · {{ $g->members_count }}/{{ $g->max_members }}</td>
                                <td class="px-5 py-3.5"><span class="px-2 py-0.5 rounded bg-white/10 uppercase font-mono text-[10px]">{{ $g->status }}</span></td>
                                <td class="px-5 py-3.5 text-right space-x-2">
                                    @if($g->status === 'open')
                                        <form action="{{ route('admin.matching-groups.close', $g->id) }}" method="POST" class="inline">@csrf<button class="text-orange-400 hover:underline font-bold uppercase">Close</button></form>
                                    @endif
                                    <form action="{{ route('admin.matching-groups.delete', $g->id) }}" method="POST" class="inline" onsubmit="return confirm('Delete group?')">@csrf @method('DELETE')<button class="text-red-400 hover:underline font-bold uppercase">Delete</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No matching groups yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($groups, 'links'))<div class="p-4 border-t border-zinc-800">{{ $groups->links() }}</div>@endif
        </div>
    @endif
</div>
@endsection
