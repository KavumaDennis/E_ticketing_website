@extends('layouts.admin')

@section('title', 'Social Content — Postcards, Memories & Stories')

@section('content')
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('admin.social', ['tab' => 'postcards']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'postcards' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Postcards ({{ $counts['postcards'] }})</a>
            <a href="{{ route('admin.social', ['tab' => 'memories']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'memories' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Memories ({{ $counts['memories'] }})</a>
            <a href="{{ route('admin.social', ['tab' => 'experiences']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'experiences' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Stories / Experiences ({{ $counts['experiences'] }})</a>
        </div>

        <form method="GET" action="{{ route('admin.social') }}" class="flex gap-2">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <input type="text" name="search" value="{{ $search }}" placeholder="Search captions / titles..." class="px-3 py-1.5 rounded-lg bg-black/50 border border-white/15 text-xs text-white">
            <button class="px-4 py-1.5 rounded-lg bg-orange-400 text-black font-bold text-xs uppercase">Search</button>
        </form>
    </div>

    @if($tab === 'postcards')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Author & Event</th>
                            <th class="px-5 py-3.5">Caption & Privacy (Editable)</th>
                            <th class="px-5 py-3.5">Engagement</th>
                            <th class="px-5 py-3.5 text-right">Delete</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($postcards as $pc)
                            <tr class="hover:bg-zinc-800/40">
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white">{{ $pc->user->first_name ?? 'User' }} {{ $pc->user->last_name ?? '' }}</div>
                                    <div class="text-orange-400/80">{{ $pc->event->event_name ?? ($pc->place->name ?? 'General') }}</div>
                                    <div class="text-zinc-500">{{ $pc->kind }} · {{ $pc->created_at->diffForHumans() }}</div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <form action="{{ route('admin.social.postcards.update', $pc->id) }}" method="POST" class="flex flex-wrap gap-2 items-center">
                                        @csrf @method('PUT')
                                        <input type="text" name="caption" value="{{ $pc->caption }}" class="flex-1 min-w-[200px] p-1.5 rounded-lg bg-black/50 border border-white/10 text-white">
                                        <select name="privacy" class="p-1.5 rounded-lg bg-black/50 border border-white/10 text-zinc-200">
                                            @foreach(['public','followers','private'] as $p)
                                                <option value="{{ $p }}" {{ $pc->privacy === $p ? 'selected' : '' }}>{{ ucfirst($p) }}</option>
                                            @endforeach
                                        </select>
                                        <button class="px-2.5 py-1.5 rounded bg-orange-400 text-black font-bold uppercase text-[10px]">Save</button>
                                    </form>
                                </td>
                                <td class="px-5 py-3.5 font-mono text-zinc-300">{{ $pc->likes_count }} likes · {{ $pc->comments_count }} cmt · {{ $pc->views_count }} views</td>
                                <td class="px-5 py-3.5 text-right">
                                    <form action="{{ route('admin.social.postcards.delete', $pc->id) }}" method="POST" onsubmit="return confirm('Delete this postcard?')">
                                        @csrf @method('DELETE')
                                        <button class="text-red-400 hover:underline font-bold uppercase">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No postcards found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($postcards, 'links'))<div class="p-4 border-t border-zinc-800">{{ $postcards->links() }}</div>@endif
        </div>
    @elseif($tab === 'memories')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Memory Title & Note</th>
                            <th class="px-5 py-3.5">User & Event</th>
                            <th class="px-5 py-3.5">Privacy & Items</th>
                            <th class="px-5 py-3.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($memories as $mem)
                            <tr class="hover:bg-zinc-800/40">
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white">{{ $mem->title ?: 'Untitled Memory' }}</div>
                                    <div class="text-zinc-400">{{ Str::limit($mem->note, 70) }}</div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <div class="text-zinc-200">{{ $mem->user->first_name ?? 'User' }} {{ $mem->user->last_name ?? '' }}</div>
                                    <div class="text-orange-400/80">{{ $mem->event->event_name ?? 'No linked event' }}</div>
                                </td>
                                <td class="px-5 py-3.5 font-mono text-zinc-300">{{ $mem->privacy }} · {{ $mem->media_count }} media · {{ $mem->postcards_count }} postcards</td>
                                <td class="px-5 py-3.5 text-right">
                                    <form action="{{ route('admin.social.memories.delete', $mem->id) }}" method="POST" onsubmit="return confirm('Delete this memory?')">
                                        @csrf @method('DELETE')
                                        <button class="text-red-400 hover:underline font-bold uppercase">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No memories found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($memories, 'links'))<div class="p-4 border-t border-zinc-800">{{ $memories->links() }}</div>@endif
        </div>
    @else
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">User</th>
                            <th class="px-5 py-3.5">Caption & Type</th>
                            <th class="px-5 py-3.5">Views & Expiry</th>
                            <th class="px-5 py-3.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($experiences as $exp)
                            <tr class="hover:bg-zinc-800/40">
                                <td class="px-5 py-3.5 text-white font-semibold">{{ $exp->user->first_name ?? 'User' }} {{ $exp->user->last_name ?? '' }}</td>
                                <td class="px-5 py-3.5">
                                    <div class="text-zinc-200">{{ $exp->caption ?: 'No caption' }}</div>
                                    <div class="text-zinc-500 uppercase font-mono">{{ $exp->media_type }}</div>
                                </td>
                                <td class="px-5 py-3.5 font-mono text-zinc-400">{{ $exp->views_count }} views · Expires {{ $exp->expires_at ? \Carbon\Carbon::parse($exp->expires_at)->diffForHumans() : '—' }}</td>
                                <td class="px-5 py-3.5 text-right">
                                    <form action="{{ route('admin.social.experiences.delete', $exp->id) }}" method="POST" onsubmit="return confirm('Delete this story?')">
                                        @csrf @method('DELETE')
                                        <button class="text-red-400 hover:underline font-bold uppercase">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No stories/experiences found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($experiences, 'links'))<div class="p-4 border-t border-zinc-800">{{ $experiences->links() }}</div>@endif
        </div>
    @endif
</div>
@endsection
