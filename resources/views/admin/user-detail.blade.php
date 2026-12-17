@extends('layouts.admin')

@section('title', 'User Control — ' . $user->first_name . ' ' . $user->last_name)

@section('content')
<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3 bg-green-400/10 border border-green-400/10 rounded-2xl p-5">
        <div class="flex items-center gap-4">
            <img src="{{ $user->profile_pic ? asset('storage/'.$user->profile_pic) : asset('default.png') }}" class="w-16 h-16 rounded-2xl object-cover bg-zinc-800 border border-white/10">
            <div>
                <h2 class="text-xl font-bold text-white">{{ $user->first_name }} {{ $user->last_name }}</h2>
                <div class="text-xs text-zinc-400 font-mono">{{ $user->email }} · {{ $user->username ? '@'.$user->username : 'no handle' }} · Joined {{ $user->created_at->format('M d, Y') }}</div>
                <div class="flex flex-wrap gap-2 mt-2">
                    <span class="px-2 py-0.5 rounded bg-green-500/15 text-green-400 text-[11px] font-mono">Tokens: {{ number_format($user->reward_balance ?? 0) }}</span>
                    <span class="px-2 py-0.5 rounded bg-orange-500/15 text-orange-400 text-[11px] font-mono">Reputation: {{ number_format($user->reputation_score ?? 0) }}</span>
                    <span class="px-2 py-0.5 rounded bg-purple-500/15 text-purple-300 text-[11px] font-mono">Creator Cash: UGX {{ number_format($user->promoter_cash_balance ?? 0) }}</span>
                    @if($user->organizer)
                        <a href="{{ route('admin.organizers.edit', $user->organizer->id) }}" class="px-2 py-0.5 rounded bg-blue-500/15 text-blue-300 text-[11px] font-bold hover:underline">Organizer: {{ $user->organizer->business_name }} →</a>
                    @endif
                </div>
            </div>
        </div>
        <div class="flex gap-2">
            <a href="{{ route('admin.users') }}" class="px-4 py-2 rounded-lg bg-white/5 border border-white/15 text-xs text-zinc-300 hover:text-white">← Back</a>
            @if($user->id !== auth()->id())
                <form action="{{ route('admin.users.delete', $user->id) }}" method="POST" onsubmit="return confirm('Permanently delete this user and all their content?')">
                    @csrf @method('DELETE')
                    <button class="px-4 py-2 rounded-lg bg-red-500/20 border border-red-500/40 text-red-300 text-xs font-bold uppercase">Delete User</button>
                </form>
            @endif
        </div>
    </div>

    {{-- MOBILE ACTIVITY COUNTS --}}
    <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-3">
        @foreach($stats as $label => $val)
            <div class="bg-green-400/10 border border-green-400/5 rounded-lg p-3 text-center">
                <div class="text-lg font-bold text-white">{{ number_format($val) }}</div>
                <div class="text-[10px] font-mono uppercase text-zinc-400 mt-0.5">{{ str_replace('_', ' ', $label) }}</div>
            </div>
        @endforeach
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {{-- EDIT USER FORM --}}
        <form action="{{ route('admin.users.update', $user->id) }}" method="POST" class="lg:col-span-2 bg-green-400/10 border border-green-400/10 rounded-2xl p-6 space-y-4">
            @csrf @method('PUT')
            <h3 class="text-xs font-mono font-bold uppercase tracking-widest text-orange-400">Account Profile & Permissions</h3>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-[11px] uppercase text-zinc-400 mb-1">First Name</label>
                    <input type="text" name="first_name" value="{{ old('first_name', $user->first_name) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                </div>
                <div>
                    <label class="block text-[11px] uppercase text-zinc-400 mb-1">Last Name</label>
                    <input type="text" name="last_name" value="{{ old('last_name', $user->last_name) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                </div>
                <div>
                    <label class="block text-[11px] uppercase text-zinc-400 mb-1">Username</label>
                    <input type="text" name="username" value="{{ old('username', $user->username) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                </div>
                <div>
                    <label class="block text-[11px] uppercase text-zinc-400 mb-1">Email</label>
                    <input type="email" name="email" value="{{ old('email', $user->email) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                </div>
                <div>
                    <label class="block text-[11px] uppercase text-zinc-400 mb-1">Phone</label>
                    <input type="text" name="phone" value="{{ old('phone', $user->phone) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                </div>
                <div>
                    <label class="block text-[11px] uppercase text-zinc-400 mb-1">Attendance Visibility</label>
                    <select name="attendance_visibility" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                        @foreach(['public' => 'Public', 'followers' => 'Followers Only', 'private' => 'Private'] as $k => $lbl)
                            <option value="{{ $k }}" {{ ($user->attendance_visibility ?? 'public') === $k ? 'selected' : '' }}>{{ $lbl }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div>
                <label class="block text-[11px] uppercase text-zinc-400 mb-1">Bio</label>
                <textarea name="bio" rows="2" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">{{ old('bio', $user->bio) }}</textarea>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2">
                <label class="flex items-center gap-2 text-xs text-zinc-300">
                    <input type="checkbox" name="is_admin" value="1" {{ $user->is_admin ? 'checked' : '' }} {{ $user->id === auth()->id() ? 'disabled' : '' }}>
                    <span>Platform Administrator</span>
                </label>
                <label class="flex items-center gap-2 text-xs text-zinc-300">
                    <input type="checkbox" name="dm_privacy_mode" value="1" {{ $user->dm_privacy_mode ? 'checked' : '' }}>
                    <span>DM Privacy Mode (Followers Only)</span>
                </label>
                <label class="flex items-center gap-2 text-xs text-zinc-300">
                    <input type="checkbox" name="show_upcoming_events" value="1" {{ $user->show_upcoming_events ? 'checked' : '' }}>
                    <span>Show Upcoming Events on Profile</span>
                </label>
                <label class="flex items-center gap-2 text-xs text-zinc-300">
                    <input type="checkbox" name="show_on_leaderboards" value="1" {{ $user->show_on_leaderboards ? 'checked' : '' }}>
                    <span>Show on Leaderboards</span>
                </label>
                @if(!$user->email_verified_at)
                    <label class="flex items-center gap-2 text-xs text-green-400">
                        <input type="checkbox" name="mark_email_verified" value="1">
                        <span>Mark Email as Verified Now</span>
                    </label>
                @else
                    <label class="flex items-center gap-2 text-xs text-red-400">
                        <input type="checkbox" name="clear_email_verified" value="1">
                        <span>Revoke Email Verification</span>
                    </label>
                @endif
            </div>

            <div class="pt-3 border-t border-white/10 flex justify-end">
                <button class="px-6 py-2.5 rounded-lg bg-orange-400 text-black font-bold text-xs uppercase">Save User Changes</button>
            </div>
        </form>

        {{-- MANUAL REWARD TOKEN ADJUSTMENT --}}
        <form action="{{ route('admin.users.tokens', $user->id) }}" method="POST" class="bg-green-400/10 border border-green-400/10 rounded-2xl p-6 space-y-4 h-fit">
            @csrf
            <h3 class="text-xs font-mono font-bold uppercase tracking-widest text-orange-400">Adjust Reward Tokens</h3>
            <p class="text-xs text-zinc-400">Current Balance: <strong class="text-green-400">{{ number_format($user->reward_balance ?? 0) }} tokens</strong></p>

            <div>
                <label class="block text-[11px] uppercase text-zinc-400 mb-1">Action</label>
                <select name="direction" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                    <option value="grant">Grant Tokens (+)</option>
                    <option value="deduct">Deduct Tokens (-)</option>
                </select>
            </div>
            <div>
                <label class="block text-[11px] uppercase text-zinc-400 mb-1">Amount</label>
                <input type="number" name="amount" min="1" required placeholder="e.g. 500" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
            </div>
            <div>
                <label class="block text-[11px] uppercase text-zinc-400 mb-1">Reason (Audit Log)</label>
                <input type="text" name="reason" required placeholder="Support compensation / adjustment" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
            </div>
            <button class="w-full py-2.5 rounded-lg bg-orange-400 text-black font-bold text-xs uppercase">Apply Token Adjustment</button>
        </form>
    </div>

    {{-- RECENT USER ACTIVITY --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="bg-green-400/10 border border-green-400/10 rounded-2xl p-5">
            <h3 class="text-xs font-mono font-bold uppercase text-orange-400 mb-3">Recent Ticket Orders</h3>
            <div class="space-y-2 text-xs">
                @forelse($recentOrders as $order)
                    <div class="flex justify-between items-center p-2.5 rounded-xl bg-black/40 border border-white/5">
                        <div>
                            <div class="text-white font-semibold">{{ $order->event->event_name ?? 'Event #'.$order->event_id }}</div>
                            <div class="text-zinc-500">{{ $order->created_at->format('M d, Y') }} · {{ $order->status }}</div>
                        </div>
                        <div class="font-mono text-green-400">UGX {{ number_format($order->total) }}</div>
                    </div>
                @empty
                    <div class="text-zinc-500">No orders yet.</div>
                @endforelse
            </div>
        </div>

        <div class="bg-green-400/10 border border-green-400/10 rounded-2xl p-5">
            <h3 class="text-xs font-mono font-bold uppercase text-orange-400 mb-3">Recent Postcards & Trends</h3>
            <div class="space-y-2 text-xs">
                @foreach($recentPostcards as $pc)
                    <div class="flex justify-between items-center p-2.5 rounded-xl bg-black/40 border border-white/5 gap-2">
                        <div class="truncate text-zinc-200"><span class="text-orange-400 uppercase font-mono">[Postcard]</span> {{ Str::limit($pc->caption ?: 'No caption', 55) }}</div>
                        <form action="{{ route('admin.social.postcards.delete', $pc->id) }}" method="POST" onsubmit="return confirm('Delete postcard?')">
                            @csrf @method('DELETE')
                            <button class="text-red-400 hover:underline shrink-0">Delete</button>
                        </form>
                    </div>
                @endforeach
                @foreach($recentTrends as $tr)
                    <div class="flex justify-between items-center p-2.5 rounded-xl bg-black/40 border border-white/5 gap-2">
                        <div class="truncate text-zinc-200"><span class="text-green-400 uppercase font-mono">[Trend]</span> {{ Str::limit($tr->caption ?: 'No caption', 55) }}</div>
                        <form action="{{ route('admin.trends.delete', $tr->id) }}" method="POST" onsubmit="return confirm('Delete trend?')">
                            @csrf @method('DELETE')
                            <button class="text-red-400 hover:underline shrink-0">Delete</button>
                        </form>
                    </div>
                @endforeach
                @if($recentPostcards->isEmpty() && $recentTrends->isEmpty())
                    <div class="text-zinc-500">No postcards or trends yet.</div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
