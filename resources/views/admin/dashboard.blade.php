@extends('layouts.admin')

@section('title', 'Overview')

@section('content')
<div class="space-y-6">

    {{-- PAGE HEADER --}}
    <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
        <div>
            <h2 class="text-2xl font-semibold tracking-tight text-white">Welcome back, {{ auth()->user()->first_name }}</h2>
            <p class="text-sm text-emerald-100/55 mt-1">Monitor platform revenue, events, organizers, and live mobile activity in one place.</p>
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ route('admin.events') }}" class="px-4 py-2 rounded-lg bg-emerald-400/10 hover:bg-emerald-400/15 border border-emerald-400/20 text-xs font-medium text-emerald-100 transition">
                Manage Events
            </a>
            <a href="{{ route('admin.pulse') }}" class="px-4 py-2 rounded-lg bg-orange-400 hover:bg-orange-300 text-zinc-950 text-xs font-semibold transition flex items-center gap-1.5">
                <span class="w-1.5 h-1.5 rounded-full bg-zinc-950 animate-pulse"></span>
                <span>PULSE Live ({{ $ecosystemStats['live_streams'] }})</span>
            </a>
        </div>
    </div>

    {{-- ATTENTION QUEUE (Only shown when action is needed) --}}
    @php
        $alerts = collect([
            ['count' => $pendingPayoutsCount, 'label' => 'Organizer payouts', 'route' => route('admin.payouts')],
            ['count' => $pendingPromoterPayoutsCount, 'label' => 'Promoter cashouts', 'route' => route('admin.marketing', ['tab' => 'payouts'])],
            ['count' => $openPaymentFlagsCount, 'label' => 'Payment flags', 'route' => route('admin.payment-flags')],
            ['count' => $openPulseReportsCount, 'label' => 'PULSE reports', 'route' => route('admin.pulse', ['tab' => 'reports'])],
            ['count' => $pendingVenueClaimsCount, 'label' => 'Venue claims', 'route' => route('admin.places', ['tab' => 'claims'])],
            ['count' => $reportedMatchRequestsCount, 'label' => 'Match reports', 'route' => route('admin.matches', ['tab' => 'requests'])],
        ])->filter(fn ($a) => $a['count'] > 0);
    @endphp

    @if($alerts->isNotEmpty())
        <div class="rounded-xl bg-amber-500/[0.08] border border-amber-400/25 px-5 py-3.5 flex flex-wrap items-center gap-3">
            <div class="flex items-center gap-2 text-xs font-semibold text-amber-400 mr-1">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4M12 17h.01"/></svg>
                <span>Needs Review</span>
            </div>
            <div class="flex flex-wrap gap-2">
                @foreach($alerts as $a)
                    <a href="{{ $a['route'] }}" class="inline-flex items-center gap-2 px-3.5 py-1 rounded-full bg-[#06120c]/85 border border-emerald-400/20 hover:border-amber-400/50 text-xs text-emerald-50 transition">
                        <span class="text-amber-400 font-semibold tabular-nums">{{ $a['count'] }}</span>
                        <span>{{ $a['label'] }}</span>
                    </a>
                @endforeach
            </div>
        </div>
    @endif

    {{-- 4 PRIMARY KPI CARDS --}}
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <a href="{{ route('admin.finance') }}" class="group admin-card p-5 transition block">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-emerald-200/65">Total Revenue</span>
                <span class="w-9 h-9 rounded-full bg-emerald-400/10 border border-emerald-400/25 text-emerald-400 flex items-center justify-center">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" x2="12" y1="2" y2="22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                </span>
            </div>
            <div class="text-2xl font-semibold text-white tracking-tight mt-3 tabular-nums">UGX {{ number_format($totalRevenue) }}</div>
            <div class="text-xs text-emerald-400/90 mt-1.5 flex items-center justify-between">
                <span>Paid ticket volume</span>
                <span class="text-emerald-200/40 group-hover:text-orange-400 transition">View →</span>
            </div>
        </a>

        <a href="{{ route('admin.users') }}" class="group admin-card p-5 transition block">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-emerald-200/65">Registered Users</span>
                <span class="w-9 h-9 rounded-full bg-emerald-400/15 border border-emerald-400/25 text-emerald-300 flex items-center justify-center">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                </span>
            </div>
            <div class="text-2xl font-semibold text-white tracking-tight mt-3 tabular-nums">{{ number_format($totalUsers) }}</div>
            <div class="text-xs text-emerald-100/55 mt-1.5 flex items-center justify-between">
                <span>{{ number_format($ecosystemStats['tickets']) }} tickets issued</span>
                <span class="text-emerald-200/40 group-hover:text-orange-400 transition">Manage →</span>
            </div>
        </a>

        <a href="{{ route('admin.organizers') }}" class="group admin-card p-5 transition block">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-emerald-200/65">Organizers</span>
                <span class="w-9 h-9 rounded-full bg-orange-400/15 border border-orange-400/25 text-orange-400 flex items-center justify-center">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect width="20" height="14" x="2" y="7" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
                </span>
            </div>
            <div class="text-2xl font-semibold text-white tracking-tight mt-3 tabular-nums">{{ number_format($totalOrganizers) }}</div>
            <div class="text-xs text-emerald-100/55 mt-1.5 flex items-center justify-between">
                <span><span class="text-emerald-400 font-medium">{{ $verifiedOrganizers }}</span> verified brands</span>
                <span class="text-emerald-200/40 group-hover:text-orange-400 transition">Settings →</span>
            </div>
        </a>

        <a href="{{ route('admin.events') }}" class="group admin-card p-5 transition block">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-emerald-200/65">Events Hosted</span>
                <span class="w-9 h-9 rounded-full bg-orange-400/15 border border-orange-400/25 text-orange-400 flex items-center justify-center">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 2v4M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/></svg>
                </span>
            </div>
            <div class="text-2xl font-semibold text-white tracking-tight mt-3 tabular-nums">{{ number_format($totalEvents) }}</div>
            <div class="text-xs text-emerald-100/55 mt-1.5 flex items-center justify-between">
                <span><span class="text-orange-400 font-medium">{{ $boostedEvents }}</span> boosted active</span>
                <span class="text-emerald-200/40 group-hover:text-orange-400 transition">Control →</span>
            </div>
        </a>
    </div>

    {{-- MAIN TWO-COLUMN WORKSPACE --}}
    <div class="grid grid-cols-1 xl:grid-cols-12 gap-6 items-start">

        {{-- LEFT COLUMN (8 cols): Transactions + Upcoming Events --}}
        <div class="xl:col-span-8 space-y-6">

            {{-- Recent Transactions --}}
            <div class="admin-card overflow-hidden">
                <div class="px-5 py-4 border-b border-emerald-400/10 flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-semibold text-white">Recent Ticket Transactions</h3>
                        <p class="text-xs text-emerald-200/50 mt-0.5">Latest purchases across mobile and web checkout</p>
                    </div>
                    <a href="{{ route('admin.finance') }}" class="text-xs font-medium text-orange-400 hover:text-orange-300 transition">View all →</a>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left">
                        <thead>
                            <tr>
                                <th class="px-5">Customer</th>
                                <th class="px-5">Event</th>
                                <th class="px-5">Status</th>
                                <th class="px-5 text-right">Amount</th>
                                <th class="px-5 text-right">Time</th>
                            </tr>
                        </thead>
                        <tbody class="text-[13px]">
                            @forelse($recentOrders as $purchase)
                                <tr>
                                    <td class="px-5 py-3.5">
                                        @if($purchase->user)
                                            <a href="{{ route('admin.users.show', $purchase->user->id) }}" class="flex items-center gap-2.5 group">
                                                <div class="w-7 h-7 rounded-full bg-emerald-400/15 border border-emerald-400/25 flex items-center justify-center text-[11px] font-semibold text-emerald-200 shrink-0">
                                                    {{ strtoupper(substr($purchase->user->first_name, 0, 1)) }}
                                                </div>
                                                <span class="font-medium text-emerald-50 group-hover:text-orange-400 transition truncate max-w-[150px]">
                                                    {{ $purchase->user->first_name }} {{ $purchase->user->last_name }}
                                                </span>
                                            </a>
                                        @else
                                            <span class="text-emerald-200/45">Guest</span>
                                        @endif
                                    </td>
                                    <td class="px-5 py-3.5 text-emerald-100/70">
                                        @if($purchase->event)
                                            <a href="{{ route('admin.events.show', $purchase->event->id) }}" class="hover:text-white transition truncate block max-w-[200px]">
                                                {{ $purchase->event->event_name }}
                                            </a>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="px-5 py-3.5">
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-medium capitalize
                                            {{ $purchase->status === 'paid' ? 'bg-emerald-400/15 text-emerald-300 border border-emerald-400/25' : 'bg-white/5 text-zinc-400 border border-white/10' }}">
                                            {{ $purchase->status }}
                                        </span>
                                    </td>
                                    <td class="px-5 py-3.5 text-right font-medium text-emerald-300 tabular-nums whitespace-nowrap">
                                        UGX {{ number_format($purchase->total) }}
                                    </td>
                                    <td class="px-5 py-3.5 text-right text-xs text-emerald-200/45 whitespace-nowrap">
                                        {{ $purchase->created_at->diffForHumans() }}
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="px-5 py-10 text-center text-sm text-emerald-200/45">No ticket transactions yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Upcoming Events --}}
            <div class="admin-card p-5">
                <div class="flex items-center justify-between mb-4">
                    <div>
                        <h3 class="text-sm font-semibold text-white">Upcoming Events</h3>
                        <p class="text-xs text-emerald-200/50 mt-0.5">Quick access to inspect or edit live listings</p>
                    </div>
                    <a href="{{ route('admin.events') }}" class="text-xs font-medium text-orange-400 hover:text-orange-300 transition">All events →</a>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    @forelse($upcomingEvents as $ev)
                        <div class="p-3.5 rounded-xl bg-green-400/10 border border-emerald-400/10 hover:border-emerald-400/35 transition flex items-center gap-3">
                            <img src="{{ $ev->first_media_url }}" alt="" class="w-12 h-12 rounded-lg object-cover bg-zinc-900 shrink-0">
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center gap-1.5">
                                    <a href="{{ route('admin.events.show', $ev->id) }}" class="text-sm font-medium text-white hover:text-orange-400 truncate transition">{{ $ev->event_name }}</a>
                                    @if($ev->is_boosted)
                                        <span class="px-2 py-0.5 rounded-full bg-orange-400/15 text-orange-400 text-[10px] font-semibold shrink-0">Boost</span>
                                    @endif
                                </div>
                                <div class="text-xs text-emerald-100/55 truncate mt-0.5">{{ optional($ev->event_date)->format('M d, Y') }} · {{ $ev->venue }}</div>
                                <div class="flex items-center gap-3 mt-1.5 text-[11px]">
                                    <a href="{{ route('admin.events.show', $ev->id) }}" class="text-orange-400 hover:underline font-medium">Inspect</a>
                                    <a href="{{ route('admin.events.edit', $ev->id) }}" class="text-emerald-200/60 hover:text-white">Edit</a>
                                </div>
                            </div>
                        </div>
                    @empty
                        <div class="col-span-2 py-8 text-center text-sm text-emerald-200/45">No upcoming events scheduled.</div>
                    @endforelse
                </div>
            </div>
        </div>

        {{-- RIGHT COLUMN (4 cols): Mobile Ecosystem Directory + Top Organizers --}}
        <div class="xl:col-span-4 space-y-6">

            {{-- Mobile Ecosystem Health & Quick Navigation --}}
            <div class="admin-card overflow-hidden">
                <div class="px-5 py-4 border-b border-emerald-400/10">
                    <h3 class="text-sm font-semibold text-white">Mobile Ecosystem</h3>
                    <p class="text-xs text-emerald-200/50 mt-0.5">Live counts across app features</p>
                </div>
                <div class="divide-y divide-emerald-400/10">
                    @php
                        $ecosystemRows = [
                            ['label' => 'PULSE Live & Moments', 'meta' => $ecosystemStats['live_streams'].' live · '.$ecosystemStats['pulse_moments'].' clips', 'route' => route('admin.pulse')],
                            ['label' => 'Postcards & Memories', 'meta' => number_format($ecosystemStats['postcards']).' postcards · '.number_format($ecosystemStats['memories']).' memories', 'route' => route('admin.social')],
                            ['label' => 'Trends', 'meta' => number_format($ecosystemStats['trends']).' posts', 'route' => route('admin.trends')],
                            ['label' => 'Communities & Calls', 'meta' => $ecosystemStats['communities'].' communities · '.$ecosystemStats['calls'].' calls', 'route' => route('admin.communities')],
                            ['label' => 'Event Match', 'meta' => number_format($ecosystemStats['matches']).' matches', 'route' => route('admin.matches')],
                            ['label' => 'Places & Daily Plans', 'meta' => $ecosystemStats['places'].' places · '.$ecosystemStats['daily_plans'].' plans', 'route' => route('admin.places')],
                            ['label' => 'Fan Marketing & Squads', 'meta' => $ecosystemStats['campaigns'].' campaigns · '.$ecosystemStats['challenges'].' challenges', 'route' => route('admin.marketing')],
                            ['label' => 'Vibe Map & Polls', 'meta' => $ecosystemStats['flash_drops'].' drops · '.$ecosystemStats['vibe_polls'].' polls', 'route' => route('admin.engagement')],
                            ['label' => 'Wishlists & Gifts', 'meta' => $ecosystemStats['wishlists'].' wishes · '.$ecosystemStats['gift_orders'].' gifts', 'route' => route('admin.wishlists')],
                            ['label' => 'Rewards & Passport', 'meta' => number_format($ecosystemStats['passport_stamps']).' stamps issued', 'route' => route('admin.rewards')],
                        ];
                    @endphp
                    @foreach($ecosystemRows as $row)
                        <a href="{{ $row['route'] }}" class="px-5 py-3 flex items-center justify-between gap-3 hover:bg-emerald-400/[0.06] transition group">
                            <div class="min-w-0">
                                <div class="text-[13px] font-medium text-emerald-50 group-hover:text-white transition truncate">{{ $row['label'] }}</div>
                                <div class="text-[11.5px] text-emerald-200/50 tabular-nums truncate">{{ $row['meta'] }}</div>
                            </div>
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="text-emerald-300/40 group-hover:text-orange-400 shrink-0 transition"><path d="m9 18 6-6-6-6"/></svg>
                        </a>
                    @endforeach
                </div>
            </div>

            {{-- Top Organizers --}}
            <div class="admin-card overflow-hidden">
                <div class="px-5 py-4 border-b border-emerald-400/10 flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-semibold text-white">Top Organizers</h3>
                        <p class="text-xs text-emerald-200/50 mt-0.5">Ranked by followers</p>
                    </div>
                    <a href="{{ route('admin.organizers') }}" class="text-xs font-medium text-orange-400 hover:text-orange-300">All →</a>
                </div>
                <div class="divide-y divide-emerald-400/10">
                    @forelse($topOrganizers as $org)
                        <div class="px-5 py-3 flex items-center justify-between gap-3">
                            <div class="flex items-center gap-3 min-w-0">
                                <img src="{{ $org->organizer_image ? asset('storage/'.$org->organizer_image) : asset('default.png') }}"
                                    alt="" class="w-9 h-9 rounded-full object-cover bg-zinc-900 border border-emerald-400/25 shrink-0">
                                <div class="min-w-0">
                                    <div class="text-[13px] font-medium text-white truncate flex items-center gap-1">
                                        <span class="truncate">{{ $org->business_name }}</span>
                                        @if($org->is_verified)
                                            <span class="text-emerald-400 text-xs shrink-0" title="Verified">✓</span>
                                        @endif
                                    </div>
                                    <div class="text-[11px] text-emerald-200/50 tabular-nums">{{ $org->events_count }} events · {{ $org->followers_count }} followers</div>
                                </div>
                            </div>
                            <a href="{{ route('admin.organizers.edit', $org->id) }}"
                                class="px-3 py-1 rounded-full bg-emerald-400/10 hover:bg-orange-400 hover:text-zinc-950 border border-emerald-400/20 text-[11px] font-medium text-emerald-100 transition shrink-0">
                                Settings
                            </a>
                        </div>
                    @empty
                        <div class="px-5 py-8 text-center text-sm text-emerald-200/45">No organizers yet.</div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
