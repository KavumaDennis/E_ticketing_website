@extends('layouts.admin')

@section('title', 'Fan Marketing, Promoters, Challenges & Squad Drops')

@section('content')
<div class="space-y-5">
    <div class="flex flex-wrap gap-2">
        <a href="{{ route('admin.marketing', ['tab' => 'payouts']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'payouts' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Promoter Payouts ({{ $counts['pending_payouts'] }} pending)</a>
        <a href="{{ route('admin.marketing', ['tab' => 'campaigns']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'campaigns' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Event Campaigns ({{ $counts['campaigns'] }})</a>
        <a href="{{ route('admin.marketing', ['tab' => 'challenges']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'challenges' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Hype Challenges ({{ $counts['challenges'] }})</a>
        <a href="{{ route('admin.marketing', ['tab' => 'squads']) }}" class="px-4 py-2 rounded-lg text-xs font-bold uppercase border {{ $tab === 'squads' ? 'bg-orange-400 text-black border-orange-400' : 'bg-black/40 text-zinc-300 border-white/15' }}">Squad Drops ({{ $counts['squads'] }})</a>
    </div>

    @if($tab === 'payouts')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Creator / Promoter</th>
                            <th class="px-5 py-3.5">Amount & Channel</th>
                            <th class="px-5 py-3.5">Status</th>
                            <th class="px-5 py-3.5 text-right">Process Payout</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($promoterPayouts as $p)
                            <tr>
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white">{{ $p->user->first_name ?? 'User' }} {{ $p->user->last_name ?? '' }}</div>
                                    <div class="text-zinc-400">{{ $p->account_name }} · {{ $p->phone }}</div>
                                </td>
                                <td class="px-5 py-3.5 font-mono">
                                    <div class="text-green-400 font-bold">{{ $p->currency ?? 'UGX' }} {{ number_format($p->amount) }}</div>
                                    <div class="text-zinc-500 uppercase">{{ $p->channel }} · {{ $p->country_code }}</div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <span class="px-2 py-0.5 rounded bg-white/10 uppercase font-mono text-[10px]">{{ $p->status }}</span>
                                    @if($p->provider_reference)<div class="text-[10px] text-zinc-400 mt-1">Ref: {{ $p->provider_reference }}</div>@endif
                                </td>
                                <td class="px-5 py-3.5 text-right">
                                    @if(in_array($p->status, ['pending', 'processing']))
                                        <form action="{{ route('admin.marketing.payouts.decide', $p->id) }}" method="POST" class="flex flex-wrap justify-end gap-1.5 items-center">
                                            @csrf
                                            <select name="status" class="p-1.5 rounded bg-black/50 border border-white/15 text-white">
                                                <option value="processing">Processing</option>
                                                <option value="paid">Mark Paid</option>
                                                <option value="rejected">Reject & Refund Wallet</option>
                                            </select>
                                            <input type="text" name="provider_reference" placeholder="Tx Ref" class="p-1.5 w-28 rounded bg-black/50 border border-white/15 text-white">
                                            <input type="text" name="admin_note" placeholder="Note" class="p-1.5 w-32 rounded bg-black/50 border border-white/15 text-white">
                                            <button class="px-3 py-1.5 rounded bg-orange-400 text-black font-bold uppercase text-[10px]">Submit</button>
                                        </form>
                                    @else
                                        <span class="text-zinc-500 italic">{{ $p->processed_at ? \Carbon\Carbon::parse($p->processed_at)->format('M d, Y') : 'Settled' }}</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No promoter payout requests yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($promoterPayouts, 'links'))<div class="p-4 border-t border-zinc-800">{{ $promoterPayouts->links() }}</div>@endif
        </div>
    @elseif($tab === 'campaigns')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Event</th>
                            <th class="px-5 py-3.5">Campaign Controls (Editable)</th>
                            <th class="px-5 py-3.5">Spent</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($campaigns as $c)
                            <tr>
                                <td class="px-5 py-3.5">
                                    <a href="{{ route('admin.events.show', $c->event_id) }}" class="font-bold text-white hover:text-orange-400">{{ $c->event->event_name ?? 'Event #'.$c->event_id }}</a>
                                    <div class="text-zinc-500">{{ $c->event->organizer->business_name ?? '' }}</div>
                                </td>
                                <td class="px-5 py-3.5">
                                    <form action="{{ route('admin.marketing.campaigns.update', $c->id) }}" method="POST" class="flex flex-wrap items-center gap-2">
                                        @csrf @method('PUT')
                                        <label class="flex items-center gap-1"><input type="checkbox" name="is_enabled" value="1" {{ $c->is_enabled ? 'checked' : '' }}> Active</label>
                                        <input type="number" step="0.1" name="commission_percent" value="{{ $c->commission_percent }}" title="Commission %" class="w-16 p-1 rounded bg-black/50 border border-white/10 text-white">%
                                        <input type="number" name="commission_fixed_ugx" value="{{ $c->commission_fixed_ugx }}" title="Fixed UGX" class="w-24 p-1 rounded bg-black/50 border border-white/10 text-white">
                                        <input type="number" name="token_bonus_per_sale" value="{{ $c->token_bonus_per_sale }}" title="Bonus Tokens" class="w-16 p-1 rounded bg-black/50 border border-white/10 text-white">pts
                                        <select name="clearing_policy" class="p-1 rounded bg-black/50 border border-white/10 text-white">
                                            @foreach(['instant','after_event','7_days'] as $pol)
                                                <option value="{{ $pol }}" {{ $c->clearing_policy === $pol ? 'selected' : '' }}>{{ $pol }}</option>
                                            @endforeach
                                        </select>
                                        <button class="px-2.5 py-1 rounded bg-orange-400 text-black font-bold uppercase text-[10px]">Save</button>
                                    </form>
                                </td>
                                <td class="px-5 py-3.5 font-mono text-green-400">UGX {{ number_format($c->total_commission_spent_ugx ?? 0) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="px-6 py-10 text-center text-zinc-500">No marketing campaigns configured yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($campaigns, 'links'))<div class="p-4 border-t border-zinc-800">{{ $campaigns->links() }}</div>@endif
        </div>
    @elseif($tab === 'challenges')
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Challenge & Event</th>
                            <th class="px-5 py-3.5">Prizes & Entries</th>
                            <th class="px-5 py-3.5">Status</th>
                            <th class="px-5 py-3.5 text-right">Delete</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($challenges as $ch)
                            <tr>
                                <td class="px-5 py-3.5">
                                    <div class="font-bold text-white">{{ $ch->title }} <span class="text-orange-400 font-mono">#{{ ltrim($ch->hashtag ?? '', '#') }}</span></div>
                                    <div class="text-zinc-400">{{ $ch->event->event_name ?? 'Event #'.$ch->event_id }}</div>
                                </td>
                                <td class="px-5 py-3.5 font-mono text-zinc-300">{{ $ch->entries_count }} entries · {{ number_format($ch->reward_tokens ?? 0) }} pts · UGX {{ number_format($ch->reward_cash_ugx ?? 0) }}</td>
                                <td class="px-5 py-3.5">
                                    <form action="{{ route('admin.marketing.challenges.status', $ch->id) }}" method="POST" class="flex items-center gap-1.5">
                                        @csrf
                                        <select name="status" class="p-1 rounded bg-black/50 border border-white/15 text-white">
                                            @foreach(['draft','active','ended'] as $st)
                                                <option value="{{ $st }}" {{ $ch->status === $st ? 'selected' : '' }}>{{ ucfirst($st) }}</option>
                                            @endforeach
                                        </select>
                                        <button class="px-2 py-1 rounded bg-orange-400 text-black font-bold uppercase text-[10px]">Set</button>
                                    </form>
                                </td>
                                <td class="px-5 py-3.5 text-right">
                                    <form action="{{ route('admin.marketing.challenges.delete', $ch->id) }}" method="POST" onsubmit="return confirm('Delete challenge?')">@csrf @method('DELETE')<button class="text-red-400 hover:underline font-bold uppercase">Delete</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No hype challenges yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($challenges, 'links'))<div class="p-4 border-t border-zinc-800">{{ $challenges->links() }}</div>@endif
        </div>
    @else
        <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="bg-orange-400 text-black font-mono uppercase">
                        <tr>
                            <th class="px-5 py-3.5">Squad & Code</th>
                            <th class="px-5 py-3.5">Event & Leader</th>
                            <th class="px-5 py-3.5">Progress & Status</th>
                            <th class="px-5 py-3.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($squads as $sq)
                            <tr>
                                <td class="px-5 py-3.5"><div class="font-bold text-white">{{ $sq->name }}</div><div class="font-mono text-orange-400">{{ $sq->code }}</div></td>
                                <td class="px-5 py-3.5"><div>{{ $sq->event->event_name ?? 'Event #'.$sq->event_id }}</div><div class="text-zinc-400">Leader: {{ $sq->leader->first_name ?? 'User' }}</div></td>
                                <td class="px-5 py-3.5 font-mono text-zinc-300">{{ $sq->current_paid_count }}/{{ $sq->target_size }} paid · {{ $sq->status }}</td>
                                <td class="px-5 py-3.5 text-right">
                                    <form action="{{ route('admin.marketing.squads.delete', $sq->id) }}" method="POST" onsubmit="return confirm('Delete squad drop?')">@csrf @method('DELETE')<button class="text-red-400 hover:underline font-bold uppercase">Delete</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-6 py-10 text-center text-zinc-500">No squad drops yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(method_exists($squads, 'links'))<div class="p-4 border-t border-zinc-800">{{ $squads->links() }}</div>@endif
        </div>
    @endif
</div>
@endsection
