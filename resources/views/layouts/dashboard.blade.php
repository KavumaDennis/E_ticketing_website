<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>@yield('title', 'Dashboard')</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script src="//unpkg.com/alpinejs" defer></script>
    <style>
        [x-cloak] {
            display: none !important;
        }

        .pw-toggle-wrap {
            position: relative;
        }

        .pw-toggle-btn {
            position: absolute;
            right: 0.3rem;
            top: 68%;
            transform: translateY(-50%);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 2.26rem;
            height: 2.26rem;
            border-radius: 10px;
            background: rgba(0, 0, 0, 0.6);
            color: rgba(251, 146, 60, 0.8);
            border: 1px solid rgba(34, 197, 94, 0.15);
            transition: background 200ms ease, color 200ms ease, transform 200ms ease;
        }

        .pw-toggle-btn:hover {
            background: rgba(0, 0, 0, 0.8);
            color: rgba(251, 146, 60, 1);
            transform: translateY(-50%) scale(1.05);
        }

        .pw-toggle-input {
            padding-right: 3rem !important;
        }
    </style>
    @stack('styles')
</head>

<body x-data="{ sidebarOpen: false }"
    class="bg-black/85 bg-[url(/public/bg-img.png)] bg-cover bg-center bg-fixed bg-blend-multiply">
    @php
        $unreadMessagesCount = auth()->check()
            ? \App\Models\Message::query()
                ->where('sender_id', '!=', auth()->id())
                ->whereHas('conversation.participants', function ($query) {
                    $query
                        ->where('user_id', auth()->id())
                        ->whereNull('deleted_at')
                        ->where(function ($q) {
                            $q->whereNull('cleared_at')->orWhereColumn(
                                'messages.created_at',
                                '>',
                                'conversation_participants.cleared_at',
                            );
                        });
                })
                ->whereDoesntHave('reads', fn($query) => $query->where('user_id', auth()->id()))
                ->count()
            : 0;
    @endphp

    {{-- Mobile Sidebar Overlay --}}
    <div x-show="sidebarOpen" x-transition:enter="transition ease-out duration-300" x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100" x-transition:leave="transition ease-in duration-200"
        x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
        class="fixed inset-0 bg-black/60 backdrop-blur-sm z-40 lg:hidden" @click="sidebarOpen = false" x-cloak></div>

    {{-- Mobile Sidebar --}}
    <div x-show="sidebarOpen" x-transition:enter="transition ease-out duration-300"
        x-transition:enter-start="-translate-x-full" x-transition:enter-end="translate-x-0"
        x-transition:leave="transition ease-in duration-200" x-transition:leave-start="translate-x-0"
        x-transition:leave-end="-translate-x-full"
        class="fixed inset-y-0 left-0 w-64 bg-black/85 bg-[url(/public/bg-img.png)] bg-cover bg-center bg-fixed  bg-blend-multiply backdrop-blur-[1px] border-r border-white/10 z-50 lg:hidden p-6 overflow-y-auto"
        x-cloak>
        <div class="flex justify-between items-center mb-8">
            <span class="text-orange-400 font-bold tracking-tighter">DASHBOARD</span>
            <button @click="sidebarOpen = false" class="text-white/60">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none"
                    stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M18 6 6 18" />
                    <path d="m6 6 12 12" />
                </svg>
            </button>
        </div>
        <div class="space-y-4">
            <a href="{{ route('user.dashboard.overview') }}"
                class="flex items-center gap-3 p-3 font-medium text-sm rounded-xl {{ request()->routeIs('user.dashboard.overview') ? 'bg-orange-400 text-black font-bold' : 'text-zinc-400' }}">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none"
                    stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                    class="lucide lucide-layout-dashboard">
                    <rect width="7" height="9" x="3" y="3" rx="1" />
                    <rect width="7" height="5" x="14" y="3" rx="1" />
                    <rect width="7" height="9" x="14" y="12" rx="1" />
                    <rect width="7" height="5" x="3" y="16" rx="1" />
                </svg>
                Overview
            </a>
            <a href="{{ route('user.dashboard.trends') }}"
                class="flex items-center gap-3 p-3 font-medium text-sm rounded-xl {{ request()->routeIs('user.dashboard.trends') ? 'bg-orange-400 text-black font-bold' : 'text-zinc-400' }}">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none"
                    stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                    class="lucide lucide-trending-up">
                    <polyline points="22 7 13.5 15.5 8.5 10.5 2 17" />
                    <polyline points="16 7 22 7 22 13" />
                </svg>
                Trends
            </a>
            <a href="{{ route('user.dashboard.events') }}"
                class="flex items-center gap-3 p-3 font-medium text-sm rounded-xl {{ request()->routeIs('user.dashboard.events') ? 'bg-orange-400 text-black font-bold' : 'text-zinc-400' }}">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none"
                    stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                    class="lucide lucide-calendar">
                    <rect width="18" height="18" x="3" y="4" rx="2" ry="2" />
                    <line x1="16" x2="16" y1="2" y2="6" />
                    <line x1="8" x2="8" y1="2" y2="6" />
                    <line x1="3" x2="21" y1="10" y2="10" />
                </svg>
                Events
            </a>
            <a href="{{ route('user.dashboard.calendar') }}"
                class="flex items-center gap-3 p-3 font-medium text-sm rounded-xl {{ request()->routeIs('user.dashboard.calendar') ? 'bg-orange-400 text-black font-bold' : 'text-zinc-400' }}">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                    fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round">
                    <rect width="18" height="18" x="3" y="4" rx="2" ry="2" />
                    <line x1="16" x2="16" y1="2" y2="6" />
                    <line x1="8" x2="8" y1="2" y2="6" />
                    <line x1="3" x2="21" y1="10" y2="10" />
                    <line x1="12" x2="12.01" y1="15" y2="15" />
                </svg>
                My Calendar
            </a>
            <hr class="border-white/10 my-4">
            <a href="{{ route('user.dashboard.tickets') }}"
                class="flex items-center gap-3 p-3 font-medium text-sm rounded-xl {{ request()->routeIs('user.dashboard.tickets') ? 'bg-orange-400 text-black font-bold' : 'text-zinc-400' }}">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                    fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round" class="lucide lucide-ticket">
                    <path
                        d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z" />
                    <path d="M13 5v2" />
                    <path d="M13 17v2" />
                    <path d="M13 11v2" />
                </svg>
                My Tickets
            </a>
            <a href="{{ route('user.dashboard.orders') }}"
                class="flex items-center gap-3 p-3 font-medium text-sm rounded-xl {{ request()->routeIs('user.dashboard.orders') ? 'bg-orange-400 text-black font-bold' : 'text-zinc-400' }}">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                    fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round" class="lucide lucide-shopping-bag">
                    <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z" />
                    <path d="M3 6h18" />
                    <path d="M16 10a4 4 0 0 1-8 0" />
                </svg>
                Orders
            </a>
            <a href="{{ route('user.dashboard.messages') }}"
                class="relative flex items-center gap-3 p-3 font-medium text-sm rounded-xl {{ request()->routeIs('user.dashboard.messages') ? 'bg-orange-400 text-black font-bold' : 'text-zinc-400' }}">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                    fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round" class="lucide lucide-message-square">
                    <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
                </svg>
                Messages
                @if ($unreadMessagesCount > 0)
                    <span
                        class="ml-auto min-w-5.5 h-5.5 px-1.5 rounded-full bg-orange-400 text-black text-[11px] font-bold flex items-center justify-center border border-black">
                        {{ $unreadMessagesCount > 99 ? '99+' : $unreadMessagesCount }}
                    </span>
                @endif
            </a>
            <a href="{{ route('user.dashboard.security') }}"
                class="flex items-center gap-3 p-3 font-medium text-sm rounded-xl {{ request()->routeIs('user.dashboard.security') ? 'bg-orange-400 text-black font-bold' : 'text-zinc-400' }}">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                    fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round" class="lucide lucide-lock">
                    <rect width="18" height="11" x="3" y="11" rx="2" ry="2" />
                    <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                </svg>
                Security
            </a>
            <a href="{{ route('user.dashboard.support') }}"
                class="flex items-center gap-3 p-3 font-medium text-sm rounded-xl {{ request()->routeIs('user.dashboard.support') ? 'bg-orange-400 text-black font-bold' : 'text-zinc-400' }}">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                    fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round" class="lucide lucide-help-circle">
                    <circle cx="12" cy="12" r="10" />
                    <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3" />
                    <line x1="12" x2="12.01" y1="17" y2="17" />
                </svg>
                Support
            </a>
        </div>
    </div>

    <div class="h-screen flex flex-col lg:grid lg:grid-cols-12 gap-3 p-3 overflow-hidden">

        {{-- Mobile Top Bar --}}
        <div class="lg:hidden flex justify-between items-center p-4 bg-green-400/10 rounded-2xl mb-2">
            <button @click="sidebarOpen = true" class="text-orange-400">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"
                    fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round">
                    <line x1="4" x2="20" y1="12" y2="12" />
                    <line x1="4" x2="20" y1="6" y2="6" />
                    <line x1="4" x2="20" y1="18" y2="18" />
                </svg>
            </button>
            <span class="text-white/70 font-bold tracking-tighter">AKAVAAKO</span>
            <a href="{{ route('user.profile', auth()->id()) }}"
                class="w-8 h-8 rounded-full bg-orange-400 flex items-center justify-center text-black font-bold text-xs hover:bg-orange-400 transition-colors">
                {{ substr(auth()->user()->first_name, 0, 1) }}
            </a>
        </div>

        <!-- FIXED SIDEBAR -->
        <nav class="col-span-2 bg-green-400/10 rounded-2xl p-4 h-fit hidden lg:block overflow-y-auto text-white/80">
            @if (auth()->user()->is_admin)
                <a href="{{ route('admin.dashboard') }}" class="block py-2 text-purple-400 font-bold mb-2">
                    <i class="fas fa-shield-alt mr-2"></i> Admin Panel
                </a>
            @endif
            <div class="space-y-1">
                <a href="{{ route('user.dashboard.overview') }}"
                    class="flex items-center gap-2 py-3 px-4 rounded-xl font-medium text-sm {{ request()->routeIs('user.dashboard.overview') ? 'bg-green-400/10 border border-green-400/5 text-orange-400/90' : 'text-zinc-400' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                        fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                        stroke-linejoin="round" class="lucide lucide-layout-dashboard">
                        <rect width="7" height="9" x="3" y="3" rx="1" />
                        <rect width="7" height="5" x="14" y="3" rx="1" />
                        <rect width="7" height="9" x="14" y="12" rx="1" />
                        <rect width="7" height="5" x="3" y="16" rx="1" />
                    </svg>
                    <span
                        class='font-medium flex items-center pl-2.5 relative after:content-[""] after:bg-zinc-400 after:absolute after:w-[3px] after:h-[10px] after:rounded-lg after:left-0'>Overview</span>
                </a>
                <a href="{{ route('user.dashboard.trends') }}"
                    class="flex items-center gap-2 py-3 px-4 rounded-xl font-medium text-sm {{ request()->routeIs('user.dashboard.trends') ? 'bg-green-400/10 border border-green-400/5 text-orange-400/90' : 'text-zinc-400' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                        fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                        stroke-linejoin="round" class="lucide lucide-trending-up">
                        <polyline points="22 7 13.5 15.5 8.5 10.5 2 17" />
                        <polyline points="16 7 22 7 22 13" />
                    </svg>
                    <span
                        class='font-medium flex items-center pl-2.5 relative after:content-[""] after:bg-zinc-400 after:absolute after:w-[3px] after:h-[10px] after:rounded-lg after:left-0'>Trends</span>
                </a>
                <a href="{{ route('user.dashboard.events') }}"
                    class="flex items-center gap-2 py-3 px-4 rounded-xl font-medium text-sm {{ request()->routeIs('user.dashboard.events') ? 'bg-green-400/10 border border-green-400/5 text-orange-400/90' : 'text-zinc-400' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                        fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                        stroke-linejoin="round" class="lucide lucide-calendar">
                        <rect width="18" height="18" x="3" y="4" rx="2" ry="2" />
                        <line x1="16" x2="16" y1="2" y2="6" />
                        <line x1="8" x2="8" y1="2" y2="6" />
                        <line x1="3" x2="21" y1="10" y2="10" />
                    </svg>
                    <span
                        class='font-medium flex items-center pl-2.5 relative after:content-[""] after:bg-zinc-400 after:absolute after:w-[3px] after:h-[10px] after:rounded-lg after:left-0'>Events</span>
                </a>
                <a href="{{ route('user.dashboard.calendar') }}"
                    class="flex items-center gap-2 py-3 px-4 rounded-xl font-medium text-sm {{ request()->routeIs('user.dashboard.calendar') ? 'bg-green-400/10 border border-green-400/5 text-orange-400/90' : 'text-zinc-400' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                        fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                        stroke-linejoin="round">
                        <rect width="18" height="18" x="3" y="4" rx="2" ry="2" />
                        <line x1="16" x2="16" y1="2" y2="6" />
                        <line x1="8" x2="8" y1="2" y2="6" />
                        <line x1="3" x2="21" y1="10" y2="10" />
                        <line x1="12" x2="12.01" y1="15" y2="15" />
                    </svg>
                    <span
                        class='font-medium flex items-center pl-2.5 relative after:content-[""] after:bg-zinc-400 after:absolute after:w-[3px] after:h-[10px] after:rounded-lg after:left-0'>My
                        Calendar</span>
                </a>
                <a href="{{ route('user.dashboard.profile') }}"
                    class="flex items-center gap-2 py-3 px-4 rounded-xl font-medium text-sm {{ request()->routeIs('user.dashboard.profile') ? 'bg-green-400/10 border border-green-400/5 text-orange-400/90' : 'text-zinc-400' }}">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                        fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                        stroke-linejoin="round" class="lucide lucide-user-round-pen-icon lucide-user-round-pen">
                        <path d="M2 21a8 8 0 0 1 10.821-7.487" />
                        <path
                            d="M21.378 16.626a1 1 0 0 0-3.004-3.004l-4.01 4.012a2 2 0 0 0-.506.854l-.837 2.87a.5.5 0 0 0 .62.62l2.87-.837a2 2 0 0 0 .854-.506z" />
                        <circle cx="10" cy="8" r="5" />
                    </svg>
                    <span
                        class='font-medium flex items-center pl-2.5 relative after:content-[""] after:bg-zinc-400 after:absolute after:w-[3px] after:h-[10px] after:rounded-lg after:left-0'>Profile</span>
                </a>
            </div>

            <hr class="my-3 border-white/10" />
            <a href="{{ route('user.dashboard.tickets') }}"
                class="flex items-center gap-2 py-3 px-4 rounded-xl font-medium text-sm {{ request()->routeIs('user.dashboard.tickets') ? 'bg-green-400/10 border border-green-400/5 text-orange-400/90' : 'text-zinc-400' }}">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                    fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round" class="lucide lucide-ticket">
                    <path
                        d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z" />
                    <path d="M13 5v2" />
                    <path d="M13 17v2" />
                    <path d="M13 11v2" />
                </svg>
                <span
                    class='font-medium flex items-center pl-2.5 relative after:content-[""] after:bg-zinc-400 after:absolute after:w-[3px] after:h-[10px] after:rounded-lg after:left-0'>My
                    Tickets</span>
            </a>
            <a href="{{ route('user.dashboard.orders') }}"
                class="flex items-center gap-2 py-3 px-4 rounded-xl font-medium text-sm {{ request()->routeIs('user.dashboard.orders') ? 'bg-green-400/10 border border-green-400/5 text-orange-400/90' : 'text-zinc-400' }}">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                    fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round" class="lucide lucide-shopping-bag">
                    <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z" />
                    <path d="M3 6h18" />
                    <path d="M16 10a4 4 0 0 1-8 0" />
                </svg>
                <span
                    class='font-medium flex items-center pl-2.5 relative after:content-[""] after:bg-zinc-400 after:absolute after:w-[3px] after:h-[10px] after:rounded-lg after:left-0'>Orders
                    & Payments</span>
            </a>
            <a href="{{ route('user.dashboard.messages') }}"
                class="flex items-center gap-2 py-3 px-4 rounded-xl font-medium text-sm {{ request()->routeIs('user.dashboard.messages') ? 'bg-green-400/10 border border-green-400/5 text-orange-400/90' : 'text-zinc-400' }}">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                    fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round" class="lucide lucide-message-square">
                    <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
                </svg>
                <span
                    class='font-medium flex items-center pl-2.5 relative after:content-[""] after:bg-zinc-400 after:absolute after:w-[3px] after:h-[10px] after:rounded-lg after:left-0'>Messages</span>
                @if ($unreadMessagesCount > 0)
                    <span
                        class="ml-auto min-w-5.5 h-5.5 px-1.5 rounded-full bg-orange-400 text-black text-[11px] font-bold flex items-center justify-center border border-black">
                        {{ $unreadMessagesCount > 99 ? '99+' : $unreadMessagesCount }}
                    </span>
                @endif
            </a>


            <a href="{{ route('user.dashboard.support') }}"
                class="flex items-center gap-2 py-3 px-4 rounded-xl font-medium text-sm {{ request()->routeIs('user.dashboard.support') ? 'bg-green-400/10 border border-green-400/5 text-orange-400/90' : 'text-zinc-400' }}">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                    fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                    stroke-linejoin="round" class="lucide lucide-help-circle">
                    <circle cx="12" cy="12" r="10" />
                    <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3" />
                    <line x1="12" x2="12.01" y1="17" y2="17" />
                </svg>
                <span
                    class='font-medium flex items-center pl-2.5 relative after:content-[""] after:bg-zinc-400 after:absolute after:w-[3px] after:h-[10px] after:rounded-lg after:left-0'>Help
                    & Support</span>
            </a>

            <hr class="my-3 border-white/10" />
            <p class="text-sm text-white/60">Signed in as</p>
            <p class="font-medium font-mono text-orange-400/70">
                {{ auth()->user()->first_name ?? auth()->user()->name }} {{ auth()->user()->last_name }}</p>
        </nav>

        <!-- RIGHT SIDE: TOP BAR + SCROLLING MAIN -->
        <div class="col-span-12 lg:col-span-10 flex flex-col overflow-hidden">

            <!-- FIXED TOP BAR -->
            <div class="p-2 bg-green-400/10 rounded-2xl w-full mb-5 flex items-center justify-end gap-3 shrink-0">
                <a href="{{ route('events.create') }}"
                    class="flex items-center gap-2 p-0.5 bg-orange-400 border border-green-400/10 rounded-3xl">
                    <div
                        class="flex items-center justify-center bg-black/90 border border-green-400/10 size-8 text-orange-400/80 rounded-full">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                            fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                            stroke-linejoin="round">
                            <path d="M5 12h14" />
                            <path d="M12 5v14" />
                        </svg>
                    </div>
                    <span class="text-xs mr-1 text-black/90 font-bold font-mono">Create Event</span>
                </a>

                <a href="{{ route('user.dashboard.saved') }}"
                    class="relative flex items-center justify-center bg-orange-400 border border-green-400/10 size-9 text-black/90 rounded-full hover:bg-orange-400 transition-colors">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                        fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                        stroke-linejoin="round" class="lucide lucide-bookmark">
                        <path d="m19 21-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z" />
                    </svg>
                    @if (auth()->user()->savedEvents()->count() > 0)
                        <span id="saved-count-badge"
                            class="absolute -top-1 -right-1 size-4 bg-red-500 text-white text-[8px] font-bold flex items-center justify-center rounded-full border border-black">
                            {{ auth()->user()->savedEvents()->count() }}
                        </span>
                    @else
                        <span id="saved-count-badge"
                            class="hidden absolute -top-1 -right-1 size-4 bg-red-500 text-white text-[8px] font-bold items-center justify-center rounded-full border border-black">
                            0
                        </span>
                    @endif
                </a>

                <a href="{{ route('user.dashboard.notifications') }}"
                    class="relative flex items-center justify-center bg-orange-400 border border-green-400/10 size-9 text-black/90 rounded-full hover:bg-orange-400 transition-colors">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                        fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                        stroke-linejoin="round" class="lucide lucide-bell">
                        <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9" />
                        <path d="M10.3 21a1.94 1.94 0 0 0 3.4 0" />
                    </svg>
                    @if (auth()->user()->unreadNotificationsCount() > 0)
                        <span
                            class="absolute -top-1 -right-1 size-4 bg-red-500 text-white text-[8px] font-bold flex items-center justify-center rounded-full border border-black">
                            {{ auth()->user()->unreadNotificationsCount() }}
                        </span>
                    @endif
                </a>

                <a href="{{ route('home') }}"
                    class="flex items-center justify-center bg-orange-400 border border-green-400/10 size-9 text-black/90 rounded-full">
                    <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                        fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                        stroke-linejoin="round" class="lucide lucide-house-icon lucide-house">
                        <path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8" />
                        <path
                            d="M3 10a2 2 0 0 1 .709-1.528l7-6a2 2 0 0 1 2.582 0l7 6A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z" />
                    </svg>
                </a>


                @auth
                    <form action="{{ route('logout') }}" method="POST">
                        @csrf
                        <button class="flex items-center p-0.5 w-fit bg-orange-400 gap-1 rounded-3xl">
                            <a class='flex gap-1 items-center'>
                                <span class='text-sm pl-2 font-medium font-mono'>Log out</span>
                                <span class='p-2 rounded-[50%] bg-black/95 text-orange-400/80'>
                                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15"
                                        viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                        stroke-linecap="round" stroke-linejoin="round"
                                        class="lucide lucide-power-icon lucide-power">
                                        <path d="M12 2v10" />
                                        <path d="M18.4 6.6a9 9 0 1 1-12.77.04" />
                                    </svg>
                                </span>
                            </a>
                        </button>
                    </form>
                @endauth
            </div>

            <!-- SCROLLABLE MAIN CONTENT -->
            <main class="overflow-y-auto pr-2  h-full">
                @yield('content')
            </main>

        </div>

    </div>

    <script>
        window.csrfToken = "{{ csrf_token() }}";
        async function postJSON(url, body = {}) {
            const res = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': window.csrfToken
                },
                body: JSON.stringify(body)
            });
            return res.json();
        }
    </script>
    <script>
        function initPasswordToggles(root = document) {
            const inputs = Array.from(root.querySelectorAll('input[type="password"]'));
            inputs.forEach((input) => {
                if (input.dataset.pwToggleAttached === 'true') return;
                input.dataset.pwToggleAttached = 'true';

                const parent = input.parentElement;
                if (!parent) return;

                parent.classList.add('pw-toggle-wrap');
                input.classList.add('pw-toggle-input');

                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'pw-toggle-btn';
                btn.setAttribute('aria-label', 'Show password');
                btn.innerHTML =
                    '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2.062 12.348a1 1 0 0 1 0-.696A10.75 10.75 0 0 1 21.938 12a1 1 0 0 1 0 .696A10.75 10.75 0 0 1 2.062 12.348Z"/><circle cx="12" cy="12" r="3"/></svg>';

                btn.addEventListener('click', () => {
                    const isHidden = input.type === 'password';
                    input.type = isHidden ? 'text' : 'password';
                    btn.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
                    btn.innerHTML = isHidden ?
                        '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m2 2 20 20"/><path d="M10.73 5.08A10.72 10.72 0 0 1 21.94 11.65a1 1 0 0 1 0 .7 10.74 10.74 0 0 1-1.82 2.78"/><path d="M6.06 6.06A10.75 10.75 0 0 0 2.06 11.65a1 1 0 0 0 0 .7 10.74 10.74 0 0 0 1.82 2.78"/><path d="M9.5 9.5a3 3 0 0 1 4 4"/></svg>' :
                        '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2.062 12.348a1 1 0 0 1 0-.696A10.75 10.75 0 0 1 21.938 12a1 1 0 0 1 0 .696A10.75 10.75 0 0 1 2.062 12.348Z"/><circle cx="12" cy="12" r="3"/></svg>';
                });

                parent.appendChild(btn);
            });
        }
        document.addEventListener('DOMContentLoaded', () => initPasswordToggles());
    </script>
    <!-- Global Experience Viewer -->
    <div id="global-experience-viewer" class="fixed inset-0 bg-black/80 hidden items-center justify-center z-[100]">
        <div
            class="w-full max-w-md bg-black/85 bg-[url(/public/bg-img.png)] bg-cover bg-center bg-fixed bg-blend-multiply relative border border-green-400/30 backdrop-blur-[1px] overflow-hidden">
            <div class="p-3">
                <div id="global-experience-progress" class="flex gap-1 w-full pl-1"></div>
                <div class="mt-3 flex items-center justify-between">
                    <div class="flex items-center gap-2 min-w-0">
                        <x-user-avatar :user="Auth::user()" size="size-7 rounded-full border border-orange-400/30" />
                        <span class="text-xs text-white/80 font-bold truncate">{{ Auth::user()->first_name }}
                            {{ Auth::user()->last_name }}</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <button id="toggle-pause-global" type="button"
                            class="size-6.5 bg-black/60 border border-green-400/20 text-white rounded-full flex items-center justify-center hover:bg-orange-400 hover:text-black transition-colors backdrop-blur-lg">
                            <i id="toggle-pause-global-icon" class="fas fa-pause text-xs"></i>
                        </button>
                        <button id="global-close-experiences" type="button"
                            class="size-6 rounded-full flex items-center justify-center bg-orange-400 text-white/70 hover:text-white px-2">
                            <i class="fa-solid fa-xmark text-xs text-black"></i>
                        </button>
                    </div>
                </div>
            </div>
            <div class="relative w-full h-[460px] bg-black">
                <img id="global-experience-image" class="w-full h-full object-cover hidden" alt="Experience">
                <video id="global-experience-video" class="w-full h-full object-cover hidden" playsinline></video>
                <button id="global-prev-experience" class="absolute left-0 top-0 w-1/3 h-full"></button>
                <button id="global-next-experience" class="absolute right-0 top-0 w-1/3 h-full"></button>
            </div>
            <div class="p-3 text-white/70 text-sm" id="global-experience-caption"></div>
        </div>
    </div>

    <script>
        // Global experience viewer state
        let globalExperiences = [];
        let globalExpIndex = 0;
        let globalExpTimer = null;
        let globalPaused = false;
        let globalStartedAt = 0;
        let globalRemainingMs = 30000;
        let globalCurrentDurationMs = 30000;

        const gViewer = document.getElementById('global-experience-viewer');
        const gCloseBtn = document.getElementById('global-close-experiences');
        const gImgEl = document.getElementById('global-experience-image');
        const gVideoEl = document.getElementById('global-experience-video');
        const gCaptionEl = document.getElementById('global-experience-caption');
        const gProgressWrap = document.getElementById('global-experience-progress');
        const gPrevBtn = document.getElementById('global-prev-experience');
        const gNextBtn = document.getElementById('global-next-experience');
        const gTogglePause = document.getElementById('toggle-pause-global');
        const gTogglePauseIcon = document.getElementById('toggle-pause-global-icon');

        function clearGlobalTimer() {
            if (globalExpTimer) {
                clearTimeout(globalExpTimer);
                globalExpTimer = null;
            }
        }

        function buildGlobalProgress() {
            gProgressWrap.innerHTML = '';
            globalExperiences.forEach((_, i) => {
                const bar = document.createElement('div');
                bar.className = 'h-1 flex-1 bg-white/10 rounded-full overflow-hidden';
                const fill = document.createElement('div');
                fill.className = 'h-full bg-orange-400/80';
                fill.style.width = i < globalExpIndex ? '100%' : '0%';
                bar.appendChild(fill);
                gProgressWrap.appendChild(bar);
            });
        }

        function setGlobalProgress(durationMs) {
            const bars = gProgressWrap.querySelectorAll('div > div');
            if (!bars[globalExpIndex]) return;
            const fill = bars[globalExpIndex];
            fill.style.transition = 'none';
            fill.style.width = '0%';
            void fill.offsetWidth; // force reflow
            requestAnimationFrame(() => {
                fill.style.transition = `width ${durationMs}ms linear`;
                fill.style.width = '100%';
            });
        }

        function setGlobalProgressPaused(remainingRatio) {
            // When pausing, freeze the progress bar at its current position
            const bars = gProgressWrap.querySelectorAll('div > div');
            if (!bars[globalExpIndex]) return;
            const fill = bars[globalExpIndex];
            fill.style.transition = 'none';
            fill.style.width = `${(1 - remainingRatio) * 100}%`;
        }

        function pauseGlobal() {
            if (globalPaused) return;
            globalPaused = true;
            const elapsed = Date.now() - globalStartedAt;
            globalRemainingMs = Math.max(0, globalCurrentDurationMs - elapsed);
            clearGlobalTimer();
            if (!gVideoEl.classList.contains('hidden')) gVideoEl.pause();
            if (gTogglePauseIcon) gTogglePauseIcon.className = 'fas fa-play text-xs';
            // Freeze the progress bar at current position
            const ratio = globalCurrentDurationMs > 0 ? globalRemainingMs / globalCurrentDurationMs : 1;
            setGlobalProgressPaused(ratio);
        }

        function resumeGlobal() {
            if (!globalPaused) return;
            globalPaused = false;
            globalStartedAt = Date.now();
            clearGlobalTimer();
            if (!gVideoEl.classList.contains('hidden')) gVideoEl.play();
            // Resume progress from current position
            setGlobalProgress(globalRemainingMs);
            globalExpTimer = setTimeout(() => showGlobalExperience(globalExpIndex + 1), globalRemainingMs);
            if (gTogglePauseIcon) gTogglePauseIcon.className = 'fas fa-pause text-xs';
        }

        function showGlobalExperience(index) {
            if (!globalExperiences.length) return;
            if (index < 0) index = globalExperiences.length - 1;
            if (index >= globalExperiences.length) {
                closeGlobalExperienceViewer();
                return;
            }
            globalExpIndex = index;
            globalPaused = false;
            if (gTogglePauseIcon) gTogglePauseIcon.className = 'fas fa-pause text-xs';

            const exp = globalExperiences[globalExpIndex];
            gCaptionEl.textContent = exp.caption || '';

            gImgEl.classList.add('hidden');
            gVideoEl.classList.add('hidden');
            gVideoEl.pause();
            gVideoEl.removeAttribute('src');

            buildGlobalProgress();

            if (exp.media_type === 'video') {
                gVideoEl.src = exp.media_url;
                gVideoEl.classList.remove('hidden');
                gVideoEl.play();
                gVideoEl.onloadedmetadata = () => {
                    // For videos, use video duration capped at 30s
                    const durationMs = Math.min(Math.max((gVideoEl.duration || 5) * 1000, 5000), 30000);
                    globalCurrentDurationMs = durationMs;
                    globalRemainingMs = durationMs;
                    globalStartedAt = Date.now();
                    setGlobalProgress(durationMs);
                    clearGlobalTimer();
                    globalExpTimer = setTimeout(() => showGlobalExperience(globalExpIndex + 1), durationMs);
                };
                gVideoEl.onended = () => showGlobalExperience(globalExpIndex + 1);
            } else {
                // For images, use 30s like WhatsApp status
                gImgEl.src = exp.media_url;
                gImgEl.classList.remove('hidden');
                globalCurrentDurationMs = 30000;
                globalRemainingMs = 30000;
                globalStartedAt = Date.now();
                clearGlobalTimer();
                setGlobalProgress(30000);
                globalExpTimer = setTimeout(() => showGlobalExperience(globalExpIndex + 1), 30000);
            }

            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || window.csrfToken;
            if (token) {
                fetch(`/experiences/${exp.id}/view`, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': token,
                        'Accept': 'application/json',
                    }
                }).catch(() => {});
            }
        }

        function closeGlobalExperienceViewer() {
            if (gViewer) {
                gViewer.classList.add('hidden');
                gViewer.classList.remove('flex');
            }
            clearGlobalTimer();
            if (gVideoEl) gVideoEl.pause();
            globalPaused = false;

            window.dispatchEvent(new CustomEvent('experiences-viewed', {
                detail: {
                    userId: window.lastViewedExperienceUserId
                }
            }));
        }

        window.openExperienceViewer = function(userId) {
            window.lastViewedExperienceUserId = userId;
            fetch(`/api/users/${userId}/experiences`)
                .then(res => res.json())
                .then(data => {
                    if (data && data.length > 0) {
                        globalExperiences = data;
                        if (gViewer) {
                            gViewer.classList.remove('hidden');
                            gViewer.classList.add('flex');
                            globalPaused = false;
                            showGlobalExperience(0);
                        }
                    }
                })
                .catch(err => console.error('Error fetching experiences', err));
        };

        if (gCloseBtn) gCloseBtn.addEventListener('click', closeGlobalExperienceViewer);
        if (gPrevBtn) gPrevBtn.addEventListener('click', () => showGlobalExperience(globalExpIndex - 1));
        if (gNextBtn) gNextBtn.addEventListener('click', () => showGlobalExperience(globalExpIndex + 1));
        if (gTogglePause) gTogglePause.addEventListener('click', () => {
            if (globalPaused) resumeGlobal();
            else pauseGlobal();
        });
    </script>
    @stack('scripts')
</body>

</html>
