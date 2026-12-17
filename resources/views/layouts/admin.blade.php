<!doctype html>
<html lang="en" class="dark">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>@yield('title', 'Admin Console') — Akavaako</title>
    @vite('resources/css/app.css')
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script src="//unpkg.com/alpinejs" defer></script>
    <style>
        [x-cloak] {
            display: none !important;
        }

        body.admin-console {
            font-family: 'Inter', 'Instrument Sans', ui-sans-serif, system-ui, -apple-system, sans-serif;
            /* background-color: #040a07;
            background-image:
                radial-gradient(ellipse 75% 45% at 15% -5%, rgba(5, 223, 114, 0.11), transparent 65%),
                radial-gradient(ellipse 55% 35% at 88% 0%, rgba(255, 137, 4, 0.07), transparent 60%);
            background-attachment: fixed; */
            color: #eef7f1;
            -webkit-font-smoothing: antialiased;
        }

        .tabular-nums {
            font-variant-numeric: tabular-nums;
        }

        /* Signature Akavaako greenish rounded glass cards across all admin pages */
        .admin-main .bg-green-400\/10,
        .admin-main .bg-green-400\/5,
        .admin-main .admin-card {
            background: color-mix(in oklab, var(--color-emerald-400) /* oklch(76.5% 0.177 163.223) */ 10%, transparent);
            border-radius: 12px;
        }

        .admin-main a.admin-card:hover,
        .admin-main .admin-card-hover:hover {
            border-color: rgba(5, 223, 114, 0.3) !important;
        }

        /* Refined greenish rounded table headers */
        .admin-main table {
            border-collapse: collapse;
        }

        .admin-main thead,
        .admin-main thead tr {
            background-color: rgba(5, 223, 114, 0.09) !important;
            color: #86efac !important;
            border-bottom: 1px solid rgba(5, 223, 114, 0.14) !important;
        }

        .admin-main thead th {
            font-size: 11px !important;
            font-weight: 600 !important;
            letter-spacing: 0.06em !important;
            text-transform: uppercase !important;
            color: #a7f3d0 !important;
            padding-top: 0.85rem !important;
            padding-bottom: 0.85rem !important;
        }

        .admin-main tbody tr {
            border-color: rgba(5, 223, 114, 0.085) !important;
            border-bottom-width: 1px !important;
            transition: background-color 140ms ease;
        }

        .admin-main tbody tr:last-child {
            border-bottom-width: 0 !important;
        }

        .admin-main tbody tr:hover {
            background-color: rgba(5, 223, 114, 0.05) !important;
        }

        /* Greenish-tinted rounded inputs, selects, and textareas */
        .admin-main input[type="text"],
        .admin-main input[type="email"],
        .admin-main input[type="number"],
        .admin-main input[type="date"],
        .admin-main input[type="datetime-local"],
        .admin-main input[type="password"],
        .admin-main select,
        .admin-main textarea {
            background-color: rgba(5, 16, 11, 0.85) !important;
            border: 1px solid rgba(5, 223, 114, 0.18) !important;
            outline: none !important;
            color: #f0fdf4 !important;
            border-radius: 8px;
            transition: border-color 150ms ease, box-shadow 150ms ease;
        }

        .admin-main input:focus,
        .admin-main select:focus,
        .admin-main textarea:focus {
            border-color: rgba(255, 137, 4, 0.7) !important;
            box-shadow: 0 0 0 3px rgba(255, 137, 4, 0.14) !important;
        }

        .admin-main select option {
            background-color: #08150e;
            color: #f0fdf4;
        }

        .admin-main input::placeholder,
        .admin-main textarea::placeholder {
            color: #6b8577 !important;
        }

        /* Clean pagination styling */
        .admin-main nav[role="navigation"] {
            color: #94b3a2;
            font-size: 0.8rem;
        }

        /* Subtle emerald-tinted scrollbars */
        ::-webkit-scrollbar {
            width: 6px;
            height: 6px;
        }
        ::-webkit-scrollbar-track {
            background: transparent;
        }
        ::-webkit-scrollbar-thumb {
            background: rgba(5, 223, 114, 0.22);
            border-radius: 999px;
        }
        ::-webkit-scrollbar-thumb:hover {
            background: rgba(5, 223, 114, 0.42);
        }
    </style>
</head>

@php
    $navGroups = [
        [
            'label' => 'Core',
            'items' => [
                ['route' => 'admin.dashboard', 'match' => 'admin.dashboard', 'label' => 'Overview', 'icon' => 'M3 13h8V3H3v10zm10 8h8V11h-8v10zM3 21h8v-6H3v6zm10-18v6h8V3h-8z'],
                ['route' => 'admin.users', 'match' => 'admin.users*', 'label' => 'Users', 'icon' => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 7a4 4 0 1 0 0-8 4 4 0 0 0 0 8M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75'],
                ['route' => 'admin.organizers', 'match' => 'admin.organizers*', 'label' => 'Organizers', 'icon' => 'M20 7H4a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2zM16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16'],
                ['route' => 'admin.events', 'match' => 'admin.events*', 'label' => 'Events', 'icon' => 'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z'],
                ['route' => 'admin.tickets', 'match' => 'admin.tickets*', 'label' => 'Tickets & Check-Ins', 'icon' => 'M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z'],
            ],
        ],
        [
            'label' => 'Mobile Live & Social',
            'items' => [
                ['route' => 'admin.pulse', 'match' => 'admin.pulse*', 'label' => 'PULSE Live', 'icon' => 'M4.9 19.1C1 15.2 1 8.8 4.9 4.9M7.8 16.2c-2.3-2.3-2.3-6.1 0-8.5M19.1 4.9c3.9 3.9 3.9 10.2 0 14.1M16.2 7.8c2.3 2.3 2.3 6.1 0 8.5M12 12h.01'],
                ['route' => 'admin.social', 'match' => 'admin.social*', 'label' => 'Postcards & Memories', 'icon' => 'M21 15V6a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2zM3 16l5-5 4 4 5-5 4 4'],
                ['route' => 'admin.trends', 'match' => 'admin.trends*', 'label' => 'Trends', 'icon' => 'M22 7 13.5 15.5 8.5 10.5 2 17M16 7h6v6'],
                ['route' => 'admin.communities', 'match' => 'admin.communities*', 'label' => 'Communities & Chats', 'icon' => 'M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z'],
                ['route' => 'admin.matches', 'match' => 'admin.matches*', 'label' => 'Event Match', 'icon' => 'M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z'],
                ['route' => 'admin.places', 'match' => 'admin.places*', 'label' => 'Places & Plans', 'icon' => 'M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z'],
            ],
        ],
        [
            'label' => 'Growth & Rewards',
            'items' => [
                ['route' => 'admin.marketing', 'match' => 'admin.marketing*', 'label' => 'Fan Marketing', 'icon' => 'm3 11 18-5v12L3 14v-3zM11.6 16.8a3 3 0 1 1-5.8-1.6'],
                ['route' => 'admin.engagement', 'match' => 'admin.engagement*', 'label' => 'Vibe Map & Polls', 'icon' => 'M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4'],
                ['route' => 'admin.wishlists', 'match' => 'admin.wishlists*', 'label' => 'Wishlists & Gifts', 'icon' => 'M20 12v10H4V12M2 7h20v5H2zM12 22V7'],
                ['route' => 'admin.rewards', 'match' => 'admin.rewards*', 'label' => 'Rewards & Passport', 'icon' => 'M6 9H4.5a2.5 2.5 0 0 1 0-5H6M18 9h1.5a2.5 2.5 0 0 0 0-5H18M4 22h16M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22M18 2H6v7a6 6 0 0 0 12 0V2Z'],
                ['route' => 'admin.promos', 'match' => 'admin.promos*', 'label' => 'Promo Codes', 'icon' => 'M12 2H2v10l9.29 9.29c.94.94 2.48.94 3.42 0l6.58-6.58c.94-.94.94-2.48 0-3.42L12 2Z'],
            ],
        ],
        [
            'label' => 'Finance & Trust',
            'items' => [
                ['route' => 'admin.finance', 'match' => 'admin.finance*', 'label' => 'Finance & Orders', 'icon' => 'M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6'],
                ['route' => 'admin.payouts', 'match' => 'admin.payouts*', 'label' => 'Organizer Payouts', 'icon' => 'M21 12V7H5a2 2 0 0 1 0-4h14v4M3 5v14a2 2 0 0 0 2 2h16v-5M18 12a2 2 0 0 0 0 4h4v-4Z'],
                ['route' => 'admin.payment-flags', 'match' => 'admin.payment-flags*', 'label' => 'Payment Flags', 'icon' => 'M20 13c0 5-3.5 7.5-7.5 8.5a1 1 0 0 1-1 0C7.5 20.5 4 18 4 13V6a2 2 0 0 1 1-1.73l6-3.5a2 2 0 0 1 2 0l6 3.5A2 2 0 0 1 20 6Z'],
                ['route' => 'admin.reviews', 'match' => 'admin.reviews*', 'label' => 'Reviews', 'icon' => 'M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z'],
                ['route' => 'admin.faqs', 'match' => 'admin.faqs*', 'label' => 'FAQs', 'icon' => 'M12 22c5.523 0 10-4.477 10-10S17.523 2 12 2 2 6.477 2 12s4.477 10 10 10zM9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3M12 17h.01'],
            ],
        ],
    ];
@endphp

<body x-data="{ sidebarOpen: false, navQuery: '' }" class="admin-console bg-black/85 bg-[url(/public/bg-img.png)] bg-cover bg-center bg-fixed bg-blend-multiply min-h-screen flex overflow-x-hidden">

    {{-- Mobile Overlay --}}
    <div x-show="sidebarOpen" x-transition.opacity @click="sidebarOpen = false"
        class="fixed inset-0 bg-black/70 backdrop-blur-sm z-40 lg:hidden" x-cloak></div>

    {{-- Mobile Slide-Over Sidebar --}}
    <aside x-show="sidebarOpen" x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="-translate-x-full" x-transition:enter-end="translate-x-0"
        x-transition:leave="transition ease-in duration-150" x-transition:leave-start="translate-x-0"
        x-transition:leave-end="-translate-x-full"
        class="fixed inset-y-0 left-0 w-72 bg-[#07140d]/95 backdrop-blur-xl border-r border-emerald-400/15 z-50 lg:hidden flex flex-col rounded-r-3xl"
        x-cloak>
        <div class="h-15 px-5 flex items-center justify-between border-b border-emerald-400/10">
            <div class="flex items-center gap-2.5">
                <div class="w-8 h-8 rounded-full bg-gradient-to-br from-orange-400 to-orange-500 flex items-center justify-center text-zinc-950 font-bold text-xs">AK</div>
                <div>
                    <div class="text-sm font-semibold text-white leading-tight">Akavaako</div>
                    <div class="text-[11px] text-emerald-300/60">Admin Console</div>
                </div>
            </div>
            <button @click="sidebarOpen = false" class="p-1.5 rounded-full text-emerald-200/60 hover:text-white hover:bg-emerald-400/10">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6 6 18M6 6l12 12"/></svg>
            </button>
        </div>
        <nav class="flex-1 overflow-y-auto px-3 py-4 space-y-5">
            @foreach ($navGroups as $group)
                <div>
                    <div class="px-3 mb-1.5 text-[11px] font-medium uppercase tracking-wider text-emerald-300/45">{{ $group['label'] }}</div>
                    <div class="space-y-0.5">
                        @foreach ($group['items'] as $item)
                            @php $active = request()->routeIs($item['match']); @endphp
                            <a href="{{ route($item['route']) }}"
                                class="flex items-center gap-2.5 px-3 py-2 rounded-xl text-[13px] font-medium transition {{ $active ? 'bg-orange-400/15 text-orange-400 border border-orange-400/30' : 'text-emerald-100/65 hover:text-white hover:bg-emerald-400/10' }}">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="shrink-0 opacity-85"><path d="{{ $item['icon'] }}"/></svg>
                                <span class="truncate">{{ $item['label'] }}</span>
                            </a>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </nav>
    </aside>

    {{-- Desktop Floating Greenish Rounded Sidebar --}}
    <aside class="hidden lg:flex lg:flex-col w-[264px] shrink-0 pr-0 p-1 h-screen sticky top-0">
        <div class="flex-1 flex flex-col bg-green-400/10 border border-green-400/5 rounded-xl backdrop-blur-xl overflow-hidden shadow-lg shadow-black/30">
            {{-- Brand --}}
            <a href="{{ route('admin.dashboard') }}" class="h-15 px-5 flex items-center gap-3 hover:bg-emerald-400/[0.05] transition">
                <div class="w-8 h-8 rounded-full bg-gradient-to-br from-orange-400 to-orange-500 flex items-center justify-center text-zinc-950 font-bold text-xs shadow-sm shadow-orange-500/25">AK</div>
                <div class="min-w-0">
                    <div class="text-sm font-semibold text-white tracking-tight leading-tight">Akavaako</div>
                    <div class="text-[11px] text-emerald-300/60 leading-tight">Admin Console</div>
                </div>
            </a>

            {{-- Quick Filter --}}
            <div class="px-3 pt-3 pb-1">
                <div class="relative">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                        class="absolute left-3.5 top-1/2 -translate-y-1/2 text-emerald-300/45 pointer-events-none">
                        <circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>
                    </svg>
                    <input x-model="navQuery" type="text" placeholder="Jump to section..."
                        class="w-full pl-9 pr-3 py-3 text-xs rounded-lg bg-[#040d08]/80 border border-emerald-400/15 text-emerald-50 placeholder-emerald-200/40 focus:outline-none focus:border-orange-400/60">
                </div>
            </div>

            {{-- Nav Links --}}
            <nav class="flex-1 overflow-y-auto px-3 py-3 space-y-5">
                @foreach ($navGroups as $group)
                    <div>
                        <div class="px-3 mb-1.5 text-[10.5px] font-semibold uppercase tracking-wider text-emerald-300/45">
                            {{ $group['label'] }}
                        </div>
                        <div class="space-y-0.5">
                            @foreach ($group['items'] as $item)
                                @php $active = request()->routeIs($item['match']); @endphp
                                <a href="{{ route($item['route']) }}"
                                    x-show="!navQuery || '{{ strtolower($item['label']) }}'.includes(navQuery.toLowerCase())"
                                    class="flex items-center gap-2.5 px-3 py-2 rounded-lg text-[13px] font-medium transition {{ $active ? 'bg-orange-400/15 text-orange-400 border border-orange-400/30 shadow-sm shadow-orange-500/10' : 'text-emerald-100/65 hover:text-white hover:bg-emerald-400/10 border border-transparent' }}">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="shrink-0 {{ $active ? 'text-orange-400' : 'text-emerald-300/50' }}"><path d="{{ $item['icon'] }}"/></svg>
                                    <span class="truncate">{{ $item['label'] }}</span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </nav>

            {{-- Admin Account Footer --}}
            <div class="p-3 bg-green-400/10 flex items-center justify-between gap-2">
                <div class="flex items-center gap-2.5 min-w-0">
                    <div class="w-8 h-8 rounded-full bg-emerald-400/15 border border-emerald-400/25 flex items-center justify-center text-xs font-semibold text-orange-400 shrink-0">
                        {{ strtoupper(substr(auth()->user()->first_name, 0, 1)) }}
                    </div>
                    <div class="min-w-0">
                        <div class="text-xs font-medium text-emerald-50 truncate">{{ auth()->user()->first_name }} {{ auth()->user()->last_name }}</div>
                        <div class="text-[10.5px] text-emerald-300/55 truncate">Administrator</div>
                    </div>
                </div>
                <form action="{{ route('logout') }}" method="POST">
                    @csrf
                    <button title="Sign out" class="p-2 rounded-full text-emerald-200/50 hover:text-red-400 hover:bg-red-500/10 transition">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>
                    </button>
                </form>
            </div>
        </div>
    </aside>

    {{-- Main Column --}}
    <div class="flex-1 flex flex-col min-w-0 min-h-screen">
        {{-- Sticky Rounded Top Header --}}
        <div class="sticky top-0 z-30 p-1">
            <header class="h-14 bg-green-400/10 rounded-lg px-4 sm:px-5 flex items-center justify-between gap-4">
                <div class="flex items-center gap-3 min-w-0">
                    <button @click="sidebarOpen = true" class="lg:hidden p-2 -ml-1 rounded-full text-emerald-200/70 hover:text-white hover:bg-emerald-400/10">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="4" x2="20" y1="12" y2="12"/><line x1="4" x2="20" y1="6" y2="6"/><line x1="4" x2="20" y1="18" y2="18"/></svg>
                    </button>
                    <div class="flex items-center gap-2 min-w-0">
                        <a href="{{ route('admin.dashboard') }}" class="text-xs text-emerald-300/55 hover:text-emerald-200 hidden sm:inline">Admin</a>
                        <span class="text-emerald-400/30 hidden sm:inline">/</span>
                        <h1 class="text-sm sm:text-base font-semibold text-white truncate">@yield('title', 'Dashboard')</h1>
                    </div>
                </div>

                <div class="flex items-center gap-2 shrink-0">
                    <a href="{{ route('admin.events') }}" class="hidden md:inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg bg-emerald-400/[0.08] hover:bg-emerald-400/15 border border-emerald-400/15 text-xs font-medium text-emerald-100/85 transition">
                        Events
                    </a>
                    <a href="{{ route('admin.organizers') }}" class="hidden md:inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg bg-emerald-400/[0.08] hover:bg-emerald-400/15 border border-emerald-400/15 text-xs font-medium text-emerald-100/85 transition">
                        Organizers
                    </a>
                    <a href="{{ route('home') }}" target="_blank"
                        class="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-orange-400 hover:bg-orange-300 text-zinc-950 text-xs font-semibold transition">
                        <span>Live Site</span>
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M7 17 17 7M7 7h10v10"/></svg>
                    </a>
                </div>
            </header>
        </div>

        {{-- Page Body --}}
        <main class="admin-main flex-1 w-full max-w-[1440px] mx-auto px-2 py-5 pl-3">
            @if (session('success'))
                <div class="mb-5 px-4 py-3 rounded-xl bg-emerald-500/10 border border-emerald-500/25 text-emerald-300 text-sm flex items-center gap-2.5">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="shrink-0"><path d="M20 6 9 17l-5-5"/></svg>
                    <span>{{ session('success') }}</span>
                </div>
            @endif

            @if (session('error'))
                <div class="mb-5 px-4 py-3 rounded-xl bg-red-500/10 border border-red-500/25 text-red-300 text-sm flex items-center gap-2.5">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="shrink-0"><circle cx="12" cy="12" r="10"/><line x1="12" x2="12" y1="8" y2="12"/><line x1="12" x2="12.01" y1="16" y2="16"/></svg>
                    <span>{{ session('error') }}</span>
                </div>
            @endif

            @if ($errors->any())
                <div class="mb-5 px-4 py-3 rounded-xl bg-red-500/10 border border-red-500/25 text-red-300 text-sm space-y-1">
                    @foreach ($errors->all() as $err)
                        <div>• {{ $err }}</div>
                    @endforeach
                </div>
            @endif

            @yield('content')
        </main>
    </div>

    @stack('scripts')
</body>

</html>
