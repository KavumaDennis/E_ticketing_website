@extends('layouts.admin')

@section('title', 'Finance & Orders')

@section('content')


    <div class="admin-card overflow-hidden">
        
        <div class="px-6 py-4 border-b border-emerald-400/10 flex flex-wrap justify-between items-center gap-4">
            <div>
                <h2 class="text-base font-semibold text-white">Transaction History</h2>
                <p class="text-zinc-500 text-xs mt-0.5">All ticket orders and platform commissions</p>
            </div>
            <div class="flex flex-wrap items-center gap-2.5">
                <div class="bg-orange-500/10 px-3.5 py-1.5 rounded-lg border border-orange-500/20 text-orange-400 text-xs font-semibold tabular-nums">
                    Total: UGX {{ number_format((float) $totalRevenue, 2) }}
                </div>
                <div class="bg-emerald-500/10 px-3.5 py-1.5 rounded-lg border border-emerald-500/20 text-emerald-400 text-xs font-semibold tabular-nums">
                    Commission: {{ config('app.currency', 'UGX') }} {{ number_format((float) ($totalCommission ?? 0), 2) }}
                </div>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left">
                <thead class="bg-orange-400 text-black/90 font-mono text-xs uppercase font-medium">
                    <tr>
                        <th class="px-6 py-4">Transaction ID</th>
                        <th class="px-6 py-4">Customer</th>
                        <th class="px-6 py-4">Event</th>
                        <th class="px-6 py-4">Amount</th>
                        <th class="px-6 py-4">Commission</th>
                        <th class="px-6 py-4">Date</th>
                    </tr>
                </thead>
                <tbody class="divide-y-3 divide-zinc-800">
                    @foreach ($purchases as $p)
                        <tr class="hover:bg-zinc-800/50 transition-colors">
                            <td class="px-6 py-4 font-mono text-xs text-zinc-500">
                                #TRX-{{ $p->id }}
                            </td>
                            <td class="px-6 py-4 flex items-center gap-3">
                                <div
                                    class="w-8 h-8 rounded-full bg-zinc-800 flex items-center justify-center text-xs font-bold text-zinc-400">
                                    {{ substr($p->user->first_name, 0, 1) }}
                                </div>
                                <span class="text-zinc-300 text-sm font-bold">{{ $p->user->first_name }} {{ $p->user->last_name }}</span>
                            </td>
                            <td class="px-6 py-4 text-zinc-400 text-sm font-bold">{{ $p->event->event_name }}</td>
                            <td class="px-6 py-4 text-green-400 font-mono font-medium">
                                {{ $p->currency ?? 'UGX' }} {{ number_format($p->total, 2) }}
                                @if (($p->base_currency ?? 'UGX') !== ($p->currency ?? 'UGX') && $p->total_base)
                                    <div class="text-[10px] text-white/40">Base: {{ $p->base_currency }}
                                        {{ number_format($p->total_base, 2) }}</div>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-orange-400/90 font-mono text-xs">
                                @if(($p->service_fee ?? null) !== null)
                                    {{ $p->base_currency ?? ($p->currency ?? 'UGX') }}
                                    {{ number_format((float) $p->service_fee, 2) }}
                                    @if(($p->platform_fee_percent ?? null) !== null)
                                        <div class="text-[10px] text-white/40">{{ number_format((float) $p->platform_fee_percent, 2) }}% tier snapshot</div>
                                    @endif
                                @else
                                    <span class="text-white/35">—</span>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-zinc-500 text-sm font-mono">{{ $p->created_at->format('M d, Y H:i') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="p-4 border-t border-zinc-800">
            {{ $purchases->links() }}
        </div>
    </div>
@endsection
