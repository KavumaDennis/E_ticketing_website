@extends('layouts.admin')

@section('title', 'Rewards Engine, Achievements & Event Passport')

@section('content')
<div class="space-y-5">
    <div class="flex flex-wrap gap-2">
        <a href="{{ route('admin.rewards', ['tab' => 'rules']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'rules' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Reward Rules ({{ $counts['rules'] }})</a>
        <a href="{{ route('admin.rewards', ['tab' => 'achievements']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'achievements' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Achievements ({{ $counts['achievements'] }})</a>
        <a href="{{ route('admin.rewards', ['tab' => 'ledger']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'ledger' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Token Ledger ({{ $counts['ledger'] }})</a>
        <a href="{{ route('admin.rewards', ['tab' => 'stamps']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'stamps' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Event Passport Stamps ({{ $counts['stamps'] }})</a>
    </div>

    @if($tab === 'rules')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Rule</th>
                            <th class="px-5 py-3.5">Parameters (Editable)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($rules as $rule)
                            <tr>
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white">{{ $rule->name }}</div>
                                    <div class="font-mono text-zinc-500">{{ $rule->key }} · {{ $rule->category }}</div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <form action="{{ route('admin.rewards.rules.update', $rule->id) }}" method="POST" class="flex flex-wrap items-center gap-2">
                                        @csrf @method('PUT')
                                        <label class="text-zinc-400">Pts <input type="number" name="tokens" value="{{ $rule->tokens }}" class="w-16 p-1 rounded bg-black/50 border border-white/10 text-white"></label>
                                        <label class="text-zinc-400">Rep <input type="number" name="reputation" value="{{ $rule->reputation }}" class="w-16 p-1 rounded bg-black/50 border border-white/10 text-white"></label>
                                        <label class="text-zinc-400">Daily Cap <input type="number" name="daily_cap" value="{{ $rule->daily_cap }}" class="w-16 p-1 rounded bg-black/50 border border-white/10 text-white"></label>
                                        <label class="text-zinc-400">Max/User <input type="number" name="max_per_user" value="{{ $rule->max_per_user }}" class="w-16 p-1 rounded bg-black/50 border border-white/10 text-white"></label>
                                        <label class="text-zinc-400">Cooldown(h) <input type="number" name="cooldown_hours" value="{{ $rule->cooldown_hours }}" class="w-14 p-1 rounded bg-black/50 border border-white/10 text-white"></label>
                                        <label class="flex items-center gap-1 text-zinc-200"><input type="checkbox" name="is_active" value="1" {{ $rule->is_active ? 'checked' : '' }}> Active</label>
                                        <button class="px-2.5 py-1 rounded bg-orange-400 text-black font-bold uppercase text-[10px]">Save</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="2" class="px-6 py-10 text-center text-zinc-500">No reward rules seeded yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @elseif($tab === 'achievements')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Key & Unlocks</th>
                            <th class="px-5 py-3.5">Achievement Config (Editable)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($achievements as $ach)
                            <tr>
                                <td class="px-5 py-3.5">
                                    <div class="font-mono text-orange-400">{{ $ach->key }}</div>
                                    <div class="text-zinc-400">{{ $ach->unlocks_count }} users unlocked</div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <form action="{{ route('admin.rewards.achievements.update', $ach->id) }}" method="POST" class="flex flex-wrap items-center gap-2">
                                        @csrf @method('PUT')
                                        <input type="text" name="name" value="{{ $ach->name }}" class="w-40 p-1 rounded bg-black/50 border border-white/10 text-white font-semibold">
                                        <input type="text" name="description" value="{{ $ach->description }}" class="flex-1 min-w-[180px] p-1 rounded bg-black/50 border border-white/10 text-zinc-300">
                                        <label class="text-zinc-400">Pts <input type="number" name="tokens" value="{{ $ach->tokens }}" class="w-16 p-1 rounded bg-black/50 border border-white/10 text-white"></label>
                                        <label class="text-zinc-400">Rep <input type="number" name="reputation_points" value="{{ $ach->reputation_points }}" class="w-16 p-1 rounded bg-black/50 border border-white/10 text-white"></label>
                                        <label class="flex items-center gap-1"><input type="checkbox" name="is_active" value="1" {{ $ach->is_active ? 'checked' : '' }}> Active</label>
                                        <button class="px-2.5 py-1 rounded bg-orange-400 text-black font-bold uppercase text-[10px]">Save</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="2" class="px-6 py-10 text-center text-zinc-500">No achievements configured yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @elseif($tab === 'ledger')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">User</th>
                            <th class="px-5 py-3.5">Delta & Balance</th>
                            <th class="px-5 py-3.5">Reason</th>
                            <th class="px-5 py-3.5 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($ledger as $entry)
                            <tr>
                                <td class="px-5 py-3 text-white font-semibold">
                                    @if($entry->user)
                                        <a href="{{ route('admin.users.show', $entry->user->id) }}" class="hover:text-orange-400">{{ $entry->user->first_name }} {{ $entry->user->last_name }}</a>
                                    @else User #{{ $entry->user_id }} @endif
                                </td>
                                <td class="px-5 py-3 font-mono {{ $entry->amount >= 0 ? 'text-green-400' : 'text-red-400' }}">
                                    {{ $entry->amount >= 0 ? '+' : '' }}{{ number_format($entry->amount) }} <span class="text-zinc-500">(bal: {{ number_format($entry->balance_after) }})</span>
                                </td>
                                <td class="px-5 py-3 text-zinc-300">{{ $entry->reason }} <span class="text-zinc-500">· {{ $entry->created_at->diffForHumans() }}</span></td>
                                <td class="px-5 py-3 text-right">
                                    <form action="{{ route('admin.rewards.ledger.reverse', $entry->id) }}" method="POST" onsubmit="return confirm('Reverse this ledger entry?')">
                                        @csrf
                                        <button class="text-orange-400 hover:underline font-bold uppercase">Reverse</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No reward ledger entries yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($ledger, 'links'))<div class="p-4 border-t border-zinc-800">{{ $ledger->links() }}</div>@endif
        </div>
    @else
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">User & Event</th>
                            <th class="px-5 py-3.5">Stamp Code & Rarity</th>
                            <th class="px-5 py-3.5">City & Vibe Peak</th>
                            <th class="px-5 py-3.5 text-right">Revoke</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($stamps as $st)
                            <tr>
                                <td class="px-5 py-3"><div class="font-bold text-white">{{ $st->user->first_name ?? 'User' }}</div><div class="text-orange-400/90">{{ $st->event->event_name ?? 'Event #'.$st->event_id }}</div></td>
                                <td class="px-5 py-3 font-mono text-zinc-300">{{ $st->stamp_code }} · <span class="uppercase text-orange-400">{{ $st->rarity }}</span></td>
                                <td class="px-5 py-3 text-zinc-400">{{ $st->city ?: '—' }} · Peak {{ $st->vibe_peak_score ?? 0 }}</td>
                                <td class="px-5 py-3 text-right">
                                    <form action="{{ route('admin.rewards.stamps.delete', $st->id) }}" method="POST" onsubmit="return confirm('Revoke this passport stamp?')">@csrf @method('DELETE')<button class="text-red-400 hover:underline font-bold uppercase">Revoke</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No event passport stamps issued yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($stamps, 'links'))<div class="p-4 border-t border-zinc-800">{{ $stamps->links() }}</div>@endif
        </div>
    @endif
</div>
@endsection
