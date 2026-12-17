@extends('layouts.admin')

@section('title', 'Manage Trends')

@section('content')
<div class="space-y-4">
    <form method="GET" action="{{ route('admin.trends') }}" class="bg-green-400/10 border border-green-400/10 rounded-2xl p-4 flex gap-3">
        <input type="text" name="search" value="{{ request('search') }}" placeholder="Search trend captions..."
            class="flex-1 px-3.5 py-2 rounded-xl bg-black/50 border border-white/15 text-sm text-white placeholder-zinc-500">
        <button class="px-5 py-2 rounded-lg bg-orange-400 text-black font-bold text-xs uppercase">Search</button>
    </form>

    <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-orange-400 text-black/90 font-mono text-xs uppercase font-medium">
                    <tr>
                        <th class="px-5 py-3.5">Trend & Caption</th>
                        <th class="px-5 py-3.5">Creator</th>
                        <th class="px-5 py-3.5">Linked Event</th>
                        <th class="px-5 py-3.5">Editor's Pick</th>
                        <th class="px-5 py-3.5 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-800">
                    @forelse($trends as $trend)
                        <tr class="hover:bg-zinc-800/50 transition-colors">
                            <td class="px-5 py-3.5">
                                <div class="flex items-start gap-3">
                                    @if($trend->is_video)
                                        <video src="{{ $trend->first_media_url }}" class="w-12 h-12 rounded-lg object-cover bg-zinc-800 shrink-0" muted loop onmouseover="this.play()" onmouseout="this.pause()"></video>
                                    @else
                                        <img src="{{ $trend->first_media_url }}" class="w-12 h-12 rounded-lg object-cover bg-zinc-800 shrink-0">
                                    @endif
                                    <form action="{{ route('admin.trends.update', $trend->id) }}" method="POST" class="flex-1 flex gap-2 items-center">
                                        @csrf @method('PUT')
                                        <input type="text" name="caption" value="{{ $trend->caption }}" class="flex-1 p-1.5 rounded-lg bg-black/40 border border-white/10 text-xs text-white min-w-[200px]">
                                        <button class="px-2.5 py-1.5 rounded-lg bg-white/10 hover:bg-orange-400 hover:text-black text-[10px] font-bold uppercase transition">Save</button>
                                    </form>
                                </div>
                                <div class="text-[11px] text-zinc-500 mt-1 ml-15">{{ $trend->likes_count }} likes · {{ $trend->comments_count }} comments · {{ $trend->created_at->diffForHumans() }}</div>
                            </td>
                            <td class="px-5 py-3.5 text-xs text-zinc-300">
                                @if($trend->user)
                                    <a href="{{ route('admin.users.show', $trend->user->id) }}" class="hover:text-orange-400">{{ $trend->user->first_name }} {{ $trend->user->last_name }}</a>
                                @else — @endif
                            </td>
                            <td class="px-5 py-3.5 text-xs text-zinc-300">
                                @if($trend->event)
                                    <a href="{{ route('admin.events.show', $trend->event->id) }}" class="text-orange-400/90 hover:underline">{{ Str::limit($trend->event->event_name, 26) }}</a>
                                @else None @endif
                            </td>
                            <td class="px-5 py-3.5">
                                <form action="{{ route('admin.trends.toggle-editors-pick', $trend->id) }}" method="POST">
                                    @csrf
                                    <button type="submit" class="px-3 py-1.5 uppercase rounded-lg text-[10px] font-bold transition {{ $trend->is_editors_pick ? 'bg-orange-400 text-black' : 'bg-zinc-800 text-zinc-400 hover:bg-zinc-700' }}">
                                        {{ $trend->is_editors_pick ? "Editor's Pick" : 'Mark Pick' }}
                                    </button>
                                </form>
                            </td>
                            <td class="px-5 py-3.5 text-right whitespace-nowrap space-x-3">
                                <a href="{{ route('trends.show', $trend->id) }}" target="_blank" class="text-blue-400 hover:text-blue-300 text-xs font-bold uppercase">View</a>
                                <form action="{{ route('admin.trends.delete', $trend->id) }}" method="POST" onsubmit="return confirm('Delete this trend?')" class="inline">
                                    @csrf @method('DELETE')
                                    <button class="text-red-400 hover:text-red-300 text-xs font-bold uppercase">Delete</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-6 py-10 text-center text-zinc-500">No trends found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="p-4 border-t border-zinc-800">{{ $trends->links() }}</div>
    </div>
</div>
@endsection
