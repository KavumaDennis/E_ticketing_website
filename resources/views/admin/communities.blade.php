@extends('layouts.admin')

@section('title', 'Communities, Messaging & Calls')

@section('content')
<div class="space-y-5">
    <div class="flex flex-wrap gap-2">
        <a href="{{ route('admin.communities', ['tab' => 'communities']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'communities' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Event Communities ({{ $counts['communities'] }})</a>
        <a href="{{ route('admin.communities', ['tab' => 'mod']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'mod' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Moderation Log ({{ $counts['mod_actions'] }})</a>
        <a href="{{ route('admin.communities', ['tab' => 'conversations']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'conversations' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Conversations ({{ $counts['conversations'] }})</a>
        <a href="{{ route('admin.communities', ['tab' => 'calls']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'calls' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Voice & Video Calls ({{ $counts['calls'] }})</a>
    </div>

    @if($tab === 'communities')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Event Community</th>
                            <th class="px-5 py-3.5">Controls</th>
                            <th class="px-5 py-3.5 text-right">Delete</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($communities as $comm)
                            <tr class="hover:bg-zinc-800/40">
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white">{{ $comm->event->event_name ?? 'Event #'.$comm->event_id }}</div>
                                    <div class="text-zinc-500">Conv #{{ $comm->conversation_id }} · Created {{ $comm->created_at->diffForHumans() }}</div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <form action="{{ route('admin.communities.update', $comm->id) }}" method="POST" class="flex flex-wrap items-center gap-4">
                                        @csrf @method('PUT')
                                        <label class="flex items-center gap-1.5 text-zinc-200"><input type="checkbox" name="is_enabled" value="1" {{ $comm->is_enabled ? 'checked' : '' }}> Enabled</label>
                                        <label class="flex items-center gap-1.5 text-zinc-200"><input type="checkbox" name="announcement_only" value="1" {{ $comm->announcement_only ? 'checked' : '' }}> Announcement Only</label>
                                        <label class="flex items-center gap-1.5 text-zinc-200"><input type="checkbox" name="is_archived" value="1" {{ $comm->archived_at ? 'checked' : '' }}> Archived</label>
                                        <button class="px-3 py-1 rounded bg-orange-400 text-black font-bold uppercase text-[10px]">Update</button>
                                    </form>
                                </td>
                                <td class="px-5 py-3.5 text-right">
                                    <form action="{{ route('admin.communities.delete', $comm->id) }}" method="POST" onsubmit="return confirm('Delete this event community?')">
                                        @csrf @method('DELETE')
                                        <button class="text-red-400 hover:underline font-bold uppercase">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="px-6 py-10 text-center text-zinc-500">No event communities created yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($communities, 'links'))<div class="p-4 border-t border-zinc-800">{{ $communities->links() }}</div>@endif
        </div>
    @elseif($tab === 'mod')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Community</th>
                            <th class="px-5 py-3.5">Action</th>
                            <th class="px-5 py-3.5">Moderator → Target</th>
                            <th class="px-5 py-3.5">Reason & Time</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($modActions as $act)
                            <tr>
                                <td class="px-5 py-3 text-white font-semibold">{{ $act->community->event->event_name ?? 'Community #'.$act->community_id }}</td>
                                <td class="px-5 py-3"><span class="px-2 py-0.5 rounded bg-red-500/15 text-red-300 uppercase font-mono">{{ $act->action }}</span></td>
                                <td class="px-5 py-3 text-zinc-300">{{ $act->actor->first_name ?? 'Mod' }} → {{ $act->targetUser->first_name ?? 'User' }}</td>
                                <td class="px-5 py-3 text-zinc-400">{{ $act->reason ?: '—' }} · {{ $act->created_at->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No moderation actions logged.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($modActions, 'links'))<div class="p-4 border-t border-zinc-800">{{ $modActions->links() }}</div>@endif
        </div>
    @elseif($tab === 'conversations')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Conversation</th>
                            <th class="px-5 py-3.5">Type / Event</th>
                            <th class="px-5 py-3.5">Participants & Messages</th>
                            <th class="px-5 py-3.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($conversations as $conv)
                            <tr>
                                <td class="px-5 py-3 text-white font-semibold">#{{ $conv->id }} {{ $conv->name ?: 'Direct Chat' }}</td>
                                <td class="px-5 py-3 text-zinc-400">{{ $conv->is_group ? 'Group' : 'Direct' }} {{ $conv->event ? '· '.$conv->event->event_name : '' }}</td>
                                <td class="px-5 py-3 font-mono text-zinc-300">{{ $conv->participants_count }} users · {{ $conv->messages_count }} msgs</td>
                                <td class="px-5 py-3 text-right">
                                    <form action="{{ route('admin.conversations.delete', $conv->id) }}" method="POST" onsubmit="return confirm('Delete this entire conversation and all messages?')">
                                        @csrf @method('DELETE')
                                        <button class="text-red-400 hover:underline font-bold uppercase">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No conversations yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($conversations, 'links'))<div class="p-4 border-t border-zinc-800">{{ $conversations->links() }}</div>@endif
        </div>
    @else
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Caller → Callee</th>
                            <th class="px-5 py-3.5">Type & Room</th>
                            <th class="px-5 py-3.5">Status & Duration</th>
                            <th class="px-5 py-3.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($calls as $call)
                            <tr>
                                <td class="px-5 py-3 text-white">{{ $call->caller->first_name ?? 'User' }} → {{ $call->callee->first_name ?? 'User' }}</td>
                                <td class="px-5 py-3 text-zinc-400 uppercase font-mono">{{ $call->call_type }} · {{ $call->room_name }}</td>
                                <td class="px-5 py-3 font-mono text-zinc-300">{{ $call->status }} · {{ $call->duration_seconds ?? 0 }}s</td>
                                <td class="px-5 py-3 text-right">
                                    @if(!in_array($call->status, ['ended','declined','missed']))
                                        <form action="{{ route('admin.calls.end', $call->id) }}" method="POST">
                                            @csrf
                                            <button class="text-red-400 hover:underline font-bold uppercase">Force End</button>
                                        </form>
                                    @else
                                        <span class="text-zinc-500">Ended</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No voice/video calls logged yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($calls, 'links'))<div class="p-4 border-t border-zinc-800">{{ $calls->links() }}</div>@endif
        </div>
    @endif
</div>
@endsection
