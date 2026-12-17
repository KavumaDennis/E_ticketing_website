@extends('layouts.admin')

@section('title', 'Manage Users')

@section('content')
<div class="space-y-4">
    <form method="GET" action="{{ route('admin.users') }}" class="bg-green-400/10 border border-green-400/10 rounded-xl p-4 flex flex-wrap gap-3 items-center">
        <input type="text" name="search" value="{{ request('search') }}" placeholder="Search name, email, username..."
            class="flex-1 min-w-[220px] px-3.5 py-2 rounded-xl bg-black/50 border border-white/15 text-sm text-white placeholder-zinc-500">
        <select name="role" class="px-3.5 py-2 rounded-lg bg-black/50 border border-white/15 text-sm text-zinc-200">
            <option value="">All Roles</option>
            <option value="admin" {{ request('role') === 'admin' ? 'selected' : '' }}>Admins</option>
            <option value="organizer" {{ request('role') === 'organizer' ? 'selected' : '' }}>Organizers</option>
            <option value="user" {{ request('role') === 'user' ? 'selected' : '' }}>Normal Users</option>
        </select>
        <button class="px-5 py-2 rounded-lg bg-orange-400 text-black font-bold text-xs uppercase">Filter</button>
        @if(request()->hasAny(['search', 'role']))
            <a href="{{ route('admin.users') }}" class="px-3 py-2 text-xs text-zinc-400 hover:text-white">Reset</a>
        @endif
    </form>

    <div class="bg-green-400/10 border border-zinc-800 rounded-2xl overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-orange-400 text-black/90 font-mono text-xs uppercase font-medium">
                    <tr>
                        <th class="px-5 py-3.5">User</th>
                        <th class="px-5 py-3.5">Email / Handle</th>
                        <th class="px-5 py-3.5">Role</th>
                        <th class="px-5 py-3.5">Balances</th>
                        <th class="px-5 py-3.5">Joined</th>
                        <th class="px-5 py-3.5 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-800">
                    @forelse($users as $user)
                        <tr class="hover:bg-zinc-800/50 transition-colors">
                            <td class="px-5 py-3.5">
                                <div class="flex items-center gap-3">
                                    <img src="{{ $user->profile_pic ? asset('storage/'.$user->profile_pic) : asset('default.png') }}" class="w-9 h-9 rounded-full object-cover bg-zinc-800">
                                    <div>
                                        <div class="font-semibold text-white">{{ $user->first_name }} {{ $user->last_name }}</div>
                                        <div class="text-[11px] text-zinc-500">ID #{{ $user->id }} · {{ $user->email_verified_at ? 'Verified' : 'Unverified' }}</div>
                                    </div>
                                </div>
                            </td>
                            <td class="px-5 py-3.5">
                                <div class="text-zinc-300 text-xs">{{ $user->email }}</div>
                                <div class="text-[11px] text-orange-400/80">{{ $user->username ? '@'.$user->username : 'No username' }}</div>
                            </td>
                            <td class="px-5 py-3.5 space-x-1">
                                @if($user->is_admin)
                                    <span class="px-2 py-0.5 bg-purple-500/15 text-purple-300 text-[11px] rounded border border-purple-500/30">Admin</span>
                                @endif
                                @if($user->organizer)
                                    <a href="{{ route('admin.organizers.edit', $user->organizer->id) }}" class="px-2 py-0.5 bg-orange-500/15 text-orange-300 text-[11px] rounded border border-orange-500/30 hover:underline">Organizer</a>
                                @endif
                                @if(!$user->is_admin && !$user->organizer)
                                    <span class="px-2 py-0.5 bg-zinc-800 text-zinc-400 text-[11px] rounded border border-zinc-700">User</span>
                                @endif
                            </td>
                            <td class="px-5 py-3.5 text-xs font-mono">
                                <div class="text-green-400">{{ number_format($user->reward_balance ?? 0) }} pts</div>
                                <div class="text-zinc-400">UGX {{ number_format($user->promoter_cash_balance ?? 0) }}</div>
                            </td>
                            <td class="px-5 py-3.5 text-zinc-500 text-xs">{{ $user->created_at->format('M d, Y') }}</td>
                            <td class="px-5 py-3.5 text-right space-x-3">
                                <a href="{{ route('admin.users.show', $user->id) }}" class="text-orange-400 hover:text-orange-300 text-xs font-bold uppercase">Manage</a>
                                @if($user->id !== auth()->id())
                                    <form action="{{ route('admin.users.delete', $user->id) }}" method="POST" onsubmit="return confirm('Permanently delete this user?')" class="inline">
                                        @csrf
                                        @method('DELETE')
                                        <button class="text-red-400 hover:text-red-300 text-xs font-bold uppercase">Delete</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-6 py-10 text-center text-zinc-500">No users match your filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="p-4 border-t border-zinc-800">{{ $users->links() }}</div>
    </div>
</div>
@endsection
