@extends('layouts.admin')

@section('title', 'Event Control Center — ' . $event->event_name)

@section('content')
<div class="space-y-6">
    {{-- HERO BAR --}}
    <div class="bg-green-400/10 border border-green-400/10 rounded-2xl p-5 flex flex-wrap items-center justify-between gap-4">
        <div class="flex items-center gap-4">
            <img src="{{ $event->first_media_url }}" class="w-20 h-20 rounded-2xl object-cover bg-zinc-900 border border-white/10">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="text-xl font-bold text-white">{{ $event->event_name }}</h2>
                    <span class="px-2 py-0.5 rounded bg-white/10 text-zinc-300 text-[10px] uppercase font-mono">{{ $event->category }}</span>
                    @if($event->is_boosted)
                        <span class="px-2 py-0.5 rounded bg-orange-500/20 text-orange-400 text-[10px] font-bold uppercase border border-orange-400/30">⚡ Boosted</span>
                    @endif
                </div>
                <div class="text-xs text-zinc-400 mt-1">
                    {{ $event->event_date ? $event->event_date->format('D, M d Y') : 'TBD' }} · {{ $event->start_time }}{{ $event->end_time ? ' – '.$event->end_time : '' }} · {{ $event->venue }} ({{ $event->location }})
                </div>
                <div class="text-xs text-zinc-500 mt-0.5">
                    Organizer:
                    @if($event->organizer)
                        <a href="{{ route('admin.organizers.edit', $event->organizer->id) }}" class="text-orange-400 hover:underline">{{ $event->organizer->business_name }}</a>
                    @else
                        Unknown
                    @endif
                </div>
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('admin.events') }}" class="px-3.5 py-2 rounded-lg bg-white/5 border border-white/15 text-xs text-zinc-300 hover:text-white">← Events</a>
            <a href="{{ route('admin.events.edit', $event->id) }}" class="px-4 py-2 rounded-lg bg-orange-400 text-black font-bold text-xs uppercase">Edit Event</a>
            <form action="{{ route('admin.events.toggle-boost', $event->id) }}" method="POST">
                @csrf
                <button class="px-4 py-2 rounded-lg bg-purple-500/20 border border-purple-500/40 text-purple-300 font-bold text-xs uppercase">
                    {{ $event->is_boosted ? 'Remove Boost' : 'Boost 7 Days' }}
                </button>
            </form>
            <a href="{{ route('event.show', $event->id) }}" target="_blank" class="px-3.5 py-2 rounded-lg bg-blue-500/15 border border-blue-500/30 text-blue-300 text-xs font-bold uppercase">Public ↗</a>
            <form action="{{ route('admin.events.delete', $event->id) }}" method="POST" onsubmit="return confirm('Permanently delete this event?')">
                @csrf @method('DELETE')
                <button class="px-3.5 py-2 rounded-lg bg-red-500/20 border border-red-500/40 text-red-300 text-xs font-bold uppercase">Delete</button>
            </form>
        </div>
    </div>

    {{-- STATS STRIP --}}
    <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-3">
        <div class="bg-green-400/10 border border-green-400/15 rounded-lg p-3"><div class="text-[10px] font-mono uppercase text-zinc-400">Revenue</div><div class="text-sm font-bold text-green-400 mt-1">UGX {{ number_format($grossRevenue) }}</div></div>
        <div class="bg-green-400/10 border border-green-400/15 rounded-lg p-3"><div class="text-[10px] font-mono uppercase text-zinc-400">Tickets Sold</div><div class="text-sm font-bold text-white mt-1">{{ number_format($ticketsSold) }}</div></div>
        <div class="bg-green-400/10 border border-green-400/15 rounded-lg p-3"><div class="text-[10px] font-mono uppercase text-zinc-400">Checked In</div><div class="text-sm font-bold text-orange-400 mt-1">{{ number_format($checkInsCount) }}</div></div>
        <div class="bg-green-400/10 border border-green-400/15 rounded-lg p-3"><div class="text-[10px] font-mono uppercase text-zinc-400">Likes</div><div class="text-sm font-bold text-white mt-1">{{ $event->likes_count }}</div></div>
        <div class="bg-green-400/10 border border-green-400/15 rounded-lg p-3"><div class="text-[10px] font-mono uppercase text-zinc-400">Comments</div><div class="text-sm font-bold text-white mt-1">{{ $event->comments_count }}</div></div>
        <div class="bg-green-400/10 border border-green-400/15 rounded-lg p-3"><div class="text-[10px] font-mono uppercase text-zinc-400">Saves</div><div class="text-sm font-bold text-white mt-1">{{ $event->saved_by_count }}</div></div>
        <div class="bg-green-400/10 border border-green-400/15 rounded-lg p-3"><div class="text-[10px] font-mono uppercase text-zinc-400">Shares</div><div class="text-sm font-bold text-white mt-1">{{ $event->shares_count }}</div></div>
        <div class="bg-green-400/10 border border-green-400/15 rounded-lg p-3"><div class="text-[10px] font-mono uppercase text-zinc-400">Trends</div><div class="text-sm font-bold text-white mt-1">{{ $event->trends_count }}</div></div>
    </div>

    {{-- TICKET TIERS + DESCRIPTION --}}
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 bg-green-400/10 border border-green-400/10 rounded-2xl p-5 space-y-3">
            <h3 class="text-xs font-mono font-bold uppercase text-orange-400">Description & Ticket Instructions</h3>
            <p class="text-sm text-zinc-300 whitespace-pre-line">{{ $event->description ?: 'No description provided.' }}</p>
            @if($event->ticket_instructions)
                <div class="p-3 rounded-lg bg-green-400/10 border border-green-400/15 text-xs text-zinc-400">
                    <strong class="text-orange-400 uppercase font-mono">Ticket Instructions:</strong> {{ $event->ticket_instructions }}
                </div>
            @endif
        </div>
        <div class="bg-green-400/10 border border-green-400/10 rounded-2xl p-5 space-y-2.5 text-xs">
            <h3 class="text-xs font-mono font-bold uppercase text-orange-400 mb-2">Ticket Inventory</h3>
            <div class="flex justify-between p-2.5 rounded-xl bg-black/40"><span class="text-zinc-400">Regular</span><span class="text-white font-mono">UGX {{ number_format($event->regular_price ?? 0) }} · {{ $event->regular_quantity ?? 0 }} qty</span></div>
            <div class="flex justify-between p-2.5 rounded-xl bg-black/40"><span class="text-zinc-400">VIP</span><span class="text-white font-mono">UGX {{ number_format($event->vip_price ?? 0) }} · {{ $event->vip_quantity ?? 0 }} qty</span></div>
            <div class="flex justify-between p-2.5 rounded-xl bg-black/40"><span class="text-zinc-400">VVIP</span><span class="text-white font-mono">UGX {{ number_format($event->vvip_price ?? 0) }} · {{ $event->vvip_quantity ?? 0 }} qty</span></div>
        </div>
    </div>

    {{-- PULSE SETTINGS + FAN MARKETING CAMPAIGN OVERRIDES --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        @php $ps = $event->pulseSetting; @endphp
        <form action="{{ route('admin.events.pulse-settings', $event->id) }}" method="POST" class="bg-green-400/10 border border-green-400/10 rounded-2xl p-5 space-y-3">
            @csrf @method('PUT')
            <h3 class="text-xs font-mono font-bold uppercase text-orange-400">PULSE Live Settings Override</h3>
            <div class="grid grid-cols-2 gap-3 text-xs">
                <div>
                    <label class="block text-zinc-400 mb-1">Status Override</label>
                    <select name="status_override" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                        <option value="">Auto (Date-based)</option>
                        @foreach(['upcoming','live','ended','archived'] as $st)
                            <option value="{{ $st }}" {{ ($ps?->status_override) === $st ? 'selected' : '' }}>{{ ucfirst($st) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-zinc-400 mb-1">Max Concurrent Streams</label>
                    <input type="number" name="max_concurrent_streams" min="1" max="50" value="{{ $ps?->max_concurrent_streams ?? 5 }}" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                </div>
                <div>
                    <label class="block text-zinc-400 mb-1">Broadcast Policy</label>
                    <select name="broadcast_policy" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                        @foreach(['verified_attendees','ticket_holders','organizer_only','open'] as $pol)
                            <option value="{{ $pol }}" {{ ($ps?->broadcast_policy ?? 'verified_attendees') === $pol ? 'selected' : '' }}>{{ str_replace('_', ' ', $pol) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-zinc-400 mb-1">Moment Upload Policy</label>
                    <select name="moment_upload_policy" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                        @foreach(['verified_attendees','ticket_holders','organizer_only','open'] as $pol)
                            <option value="{{ $pol }}" {{ ($ps?->moment_upload_policy ?? 'verified_attendees') === $pol ? 'selected' : '' }}>{{ str_replace('_', ' ', $pol) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-span-2">
                    <label class="block text-zinc-400 mb-1">Viewing Policy</label>
                    <select name="viewing_policy" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                        @foreach(['public','ticket_holders','verified_attendees'] as $pol)
                            <option value="{{ $pol }}" {{ ($ps?->viewing_policy ?? 'public') === $pol ? 'selected' : '' }}>{{ str_replace('_', ' ', $pol) }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="flex flex-wrap gap-4 text-xs pt-1">
                <label class="flex items-center gap-1.5"><input type="checkbox" name="is_enabled" value="1" {{ ($ps?->is_enabled ?? true) ? 'checked' : '' }}> PULSE Enabled</label>
                <label class="flex items-center gap-1.5"><input type="checkbox" name="allow_replays" value="1" {{ ($ps?->allow_replays ?? true) ? 'checked' : '' }}> Allow Replays</label>
                <label class="flex items-center gap-1.5"><input type="checkbox" name="archive_moments_visible" value="1" {{ ($ps?->archive_moments_visible ?? true) ? 'checked' : '' }}> Archive Visible</label>
                <label class="flex items-center gap-1.5"><input type="checkbox" name="require_age_confirmation" value="1" {{ ($ps?->require_age_confirmation ?? false) ? 'checked' : '' }}> 18+ Gate</label>
            </div>
            <button class="px-5 py-2 rounded-lg bg-orange-400 text-black font-bold text-xs uppercase">Save PULSE Settings</button>
        </form>

        @php $mc = $event->marketingCampaign; @endphp
        <form action="{{ route('admin.events.marketing-campaign', $event->id) }}" method="POST" class="bg-green-400/10 border border-green-400/10 rounded-2xl p-5 space-y-3">
            @csrf @method('PUT')
            <h3 class="text-xs font-mono font-bold uppercase text-orange-400">Fan Marketing Campaign Override</h3>
            <div class="grid grid-cols-2 gap-3 text-xs">
                <div>
                    <label class="block text-zinc-400 mb-1">Commission %</label>
                    <input type="number" step="0.1" name="commission_percent" value="{{ $mc?->commission_percent ?? 5 }}" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                </div>
                <div>
                    <label class="block text-zinc-400 mb-1">Fixed Commission (UGX)</label>
                    <input type="number" name="commission_fixed_ugx" value="{{ $mc?->commission_fixed_ugx ?? 0 }}" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                </div>
                <div>
                    <label class="block text-zinc-400 mb-1">Token Bonus / Sale</label>
                    <input type="number" name="token_bonus_per_sale" value="{{ $mc?->token_bonus_per_sale ?? 25 }}" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                </div>
                <div>
                    <label class="block text-zinc-400 mb-1">Max Budget (UGX)</label>
                    <input type="number" name="max_promoter_budget_ugx" value="{{ $mc?->max_promoter_budget_ugx }}" placeholder="Unlimited" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                </div>
                <div class="col-span-2">
                    <label class="block text-zinc-400 mb-1">Clearing Policy</label>
                    <select name="clearing_policy" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white">
                        @foreach(['instant' => 'Instant', 'after_event' => 'After Event', '7_days' => '7 Days Hold'] as $k => $v)
                            <option value="{{ $k }}" {{ ($mc?->clearing_policy ?? 'after_event') === $k ? 'selected' : '' }}>{{ $v }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <label class="flex items-center gap-2 text-xs pt-1"><input type="checkbox" name="is_enabled" value="1" {{ ($mc?->is_enabled ?? false) ? 'checked' : '' }}> Campaign Active</label>
            <button class="px-5 py-2 rounded-lg bg-orange-400 text-black font-bold text-xs uppercase">Save Campaign Settings</button>
        </form>
    </div>

    {{-- EVENT COMMENTS + PULSE STREAMS / MOMENTS / PROMPTS --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="bg-green-400/10 border border-green-400/10 rounded-2xl p-5 space-y-3">
            <h3 class="text-xs font-mono font-bold uppercase text-orange-400">Event Comments ({{ $comments->count() }})</h3>
            <div class="space-y-2 max-h-72 overflow-y-auto pr-1 text-xs">
                @forelse($comments as $c)
                    <div class="p-3 rounded-xl bg-black/40 border border-white/5 flex justify-between gap-3">
                        <div>
                            <div class="text-white font-semibold">{{ $c->user->first_name ?? 'User' }} <span class="text-zinc-500 font-normal">{{ $c->created_at->diffForHumans() }}</span></div>
                            <div class="text-zinc-300 mt-0.5">{{ $c->body ?? $c->comment }}</div>
                        </div>
                        <form action="{{ route('admin.event-comments.delete', $c->id) }}" method="POST" onsubmit="return confirm('Delete comment?')">
                            @csrf @method('DELETE')
                            <button class="text-red-400 hover:underline shrink-0">Delete</button>
                        </form>
                    </div>
                @empty
                    <div class="text-zinc-500">No comments on this event.</div>
                @endforelse
            </div>
        </div>

        <div class="bg-green-400/10 border border-green-400/10 rounded-2xl p-5 space-y-3">
            <h3 class="text-xs font-mono font-bold uppercase text-orange-400">Event Mobile Activity (Streams · Challenges · Squads · Drops)</h3>
            <div class="space-y-2 max-h-72 overflow-y-auto pr-1 text-xs">
                @foreach($streams as $s)
                    <div class="p-2.5 rounded-xl bg-black/40 border border-white/5 flex justify-between items-center gap-2">
                        <div><span class="text-red-400 font-mono uppercase">[Stream {{ $s->status }}]</span> {{ $s->title ?: 'Untitled' }} · {{ $s->viewer_count }} viewers</div>
                        @if($s->status === 'active')
                            <form action="{{ route('admin.pulse.streams.terminate', $s->id) }}" method="POST">@csrf <button class="text-red-400 font-bold uppercase">Terminate</button></form>
                        @endif
                    </div>
                @endforeach
                @foreach($challenges as $ch)
                    <div class="p-2.5 rounded-xl bg-black/40 border border-white/5 flex justify-between items-center gap-2">
                        <div><span class="text-orange-400 font-mono uppercase">[Challenge {{ $ch->status }}]</span> {{ $ch->title }} ({{ $ch->entries_count }} entries)</div>
                        <form action="{{ route('admin.marketing.challenges.delete', $ch->id) }}" method="POST" onsubmit="return confirm('Delete challenge?')">@csrf @method('DELETE')<button class="text-red-400">Delete</button></form>
                    </div>
                @endforeach
                @foreach($squadDrops as $sq)
                    <div class="p-2.5 rounded-xl bg-black/40 border border-white/5 flex justify-between items-center gap-2">
                        <div><span class="text-green-400 font-mono uppercase">[Squad {{ $sq->code }}]</span> {{ $sq->name }} ({{ $sq->current_paid_count }}/{{ $sq->target_size }})</div>
                        <form action="{{ route('admin.marketing.squads.delete', $sq->id) }}" method="POST" onsubmit="return confirm('Delete squad?')">@csrf @method('DELETE')<button class="text-red-400">Delete</button></form>
                    </div>
                @endforeach
                @foreach($flashDrops as $fd)
                    <div class="p-2.5 rounded-xl bg-black/40 border border-white/5 flex justify-between items-center gap-2">
                        <div><span class="text-purple-400 font-mono uppercase">[Flash Drop]</span> {{ $fd->title }} ({{ $fd->claims_count }}/{{ $fd->max_claims }})</div>
                        <form action="{{ route('admin.engagement.drops.delete', $fd->id) }}" method="POST" onsubmit="return confirm('Delete flash drop?')">@csrf @method('DELETE')<button class="text-red-400">Delete</button></form>
                    </div>
                @endforeach
                @if($streams->isEmpty() && $challenges->isEmpty() && $squadDrops->isEmpty() && $flashDrops->isEmpty())
                    <div class="text-zinc-500">No PULSE streams, challenges, squads, or flash drops attached to this event yet.</div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
