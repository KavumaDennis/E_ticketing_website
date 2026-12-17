@extends('layouts.admin')

@section('title', 'Organizer Full Settings — ' . $organizer->business_name)

@section('content')
<div class="space-y-6">
    {{-- HEADER + FINANCIAL KPI STRIP --}}
    <div class="bg-green-400/10 border border-green-400/10 rounded-2xl overflow-hidden">
        <div class="p-6 border-b border-zinc-800 bg-black/30 flex flex-wrap items-center justify-between gap-4">
            <div class="flex items-center gap-4">
                <img src="{{ $organizer->organizer_image ? asset('storage/'.$organizer->organizer_image) : asset('default.png') }}"
                    class="w-16 h-16 rounded-2xl object-cover bg-zinc-800 border border-white/10">
                <div>
                    <div class="flex items-center gap-2">
                        <h2 class="text-xl font-bold text-white">{{ $organizer->business_name }}</h2>
                        @if($organizer->is_verified)
                            <span class="px-2 py-0.5 rounded-full bg-green-500/20 text-green-400 text-[10px] font-bold uppercase border border-green-500/30">Verified</span>
                        @else
                            <span class="px-2 py-0.5 rounded-full bg-zinc-800 text-zinc-400 text-[10px] font-bold uppercase">Unverified</span>
                        @endif
                        <span class="px-2 py-0.5 rounded-full bg-orange-400/15 text-orange-400 text-[10px] font-mono font-bold uppercase">{{ $organizer->tier ?? 'free' }}</span>
                        @if(($organizer->upgraded_via ?? 'manual') === 'auto_threshold')
                            <span class="px-2 py-0.5 rounded-full bg-purple-500/20 text-purple-300 text-[10px] font-bold uppercase border border-purple-500/30">Auto-Upgraded (&gt;10 Events)</span>
                        @endif
                    </div>
                    <p class="text-zinc-400 text-xs font-mono mt-0.5">
                        {{ $organizer->business_email }}
                        @if($organizer->user)
                            · Owner: <a href="{{ route('admin.users.show', $organizer->user->id) }}" class="text-orange-400 hover:underline">{{ $organizer->user->first_name }} {{ $organizer->user->last_name }}</a>
                        @endif
                    </p>
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('admin.organizers') }}" class="px-3.5 py-2 bg-white/5 border border-white/15 rounded-lg text-xs text-zinc-300 hover:text-white">← All Organizers</a>
                <a href="{{ route('admin.organizers.analytics', $organizer->id) }}" class="px-3.5 py-2 bg-purple-500/15 text-purple-300 border border-purple-500/30 rounded-lg text-xs font-bold uppercase">Deep Analytics</a>
                <a href="{{ route('organizer.details', $organizer->id) }}" target="_blank" class="px-3.5 py-2 bg-blue-500/15 text-blue-300 border border-blue-500/30 rounded-lg text-xs font-bold uppercase">Public Page ↗</a>
            </div>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 p-5">
            <div class="bg-green-400/10 border border-green-400/15 rounded p-3">
                <div class="text-[10px] uppercase font-mono text-zinc-400">Net Earnings</div>
                <div class="text-sm font-bold text-green-400 mt-1">UGX {{ number_format($financials['total_earnings']) }}</div>
            </div>
            <div class="bg-green-400/10 border border-green-400/15 rounded p-3">
                <div class="text-[10px] uppercase font-mono text-zinc-400">Available Balance</div>
                <div class="text-sm font-bold text-orange-400 mt-1">UGX {{ number_format($financials['available_balance']) }}</div>
            </div>
            <div class="bg-green-400/10 border border-green-400/15 rounded p-3">
                <div class="text-[10px] uppercase font-mono text-zinc-400">Paid Out</div>
                <div class="text-sm font-bold text-white mt-1">UGX {{ number_format($financials['paid_out']) }}</div>
            </div>
            <div class="bg-green-400/10 border border-green-400/15 rounded p-3">
                <div class="text-[10px] uppercase font-mono text-zinc-400">Tickets Sold</div>
                <div class="text-sm font-bold text-white mt-1">{{ number_format($financials['tickets_sold']) }}</div>
            </div>
            <div class="bg-green-400/10 border border-green-400/15 rounded p-3">
                <div class="text-[10px] uppercase font-mono text-zinc-400">Events / Followers</div>
                <div class="text-sm font-bold text-white mt-1">{{ $organizer->events_count }} / {{ $organizer->followers_count }}</div>
            </div>
            <div class="bg-green-400/10 border border-green-400/15 rounded p-3">
                <div class="text-[10px] uppercase font-mono text-zinc-400">Team / Promos</div>
                <div class="text-sm font-bold text-white mt-1">{{ $organizer->members_count }} / {{ $organizer->promo_codes_count }}</div>
            </div>
        </div>
    </div>

    {{-- FULL ORGANIZER SETTINGS FORM --}}
    <form action="{{ route('admin.organizers.update', $organizer->id) }}" method="POST" enctype="multipart/form-data"
        class="bg-green-400/10 border border-green-400/10 rounded-2xl p-6 space-y-8">
        @csrf
        @method('PUT')

        {{-- Section 1: Core Business Profile & Oversight --}}
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
            <div class="space-y-4">
                <h3 class="text-orange-400 text-xs font-mono font-bold uppercase tracking-widest border-b border-white/10 pb-2">1. Core Business Profile</h3>
                <div>
                    <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Business Name</label>
                    <input type="text" name="business_name" value="{{ old('business_name', $organizer->business_name) }}" required
                        class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Business Email</label>
                        <input type="email" name="business_email" value="{{ old('business_email', $organizer->business_email) }}" required
                            class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                    </div>
                    <div>
                        <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Public Contact Email</label>
                        <input type="email" name="contact_email" value="{{ old('contact_email', $organizer->contact_email) }}"
                            class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                    </div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Contact Number</label>
                        <input type="text" name="contact_number" value="{{ old('contact_number', $organizer->contact_number) }}"
                            class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                    </div>
                    <div>
                        <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Business Website</label>
                        <input type="text" name="business_website" value="{{ old('business_website', $organizer->business_website) }}" placeholder="https://..."
                            class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                    </div>
                </div>
                <div>
                    <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Description / Bio</label>
                    <textarea name="description" rows="3" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">{{ old('description', $organizer->description) }}</textarea>
                </div>
                <div>
                    <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Replace Logo / Avatar</label>
                    <input type="file" name="organizer_image" accept="image/*" class="w-full text-xs text-zinc-400">
                </div>
            </div>

            <div class="space-y-4">
                <h3 class="text-orange-400 text-xs font-mono font-bold uppercase tracking-widest border-b border-white/10 pb-2">2. Platform Oversight & Compliance</h3>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Service Tier</label>
                        <select name="tier" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                            <option value="free" {{ $organizer->tier === 'free' ? 'selected' : '' }}>Standard (Free)</option>
                            <option value="pro" {{ $organizer->tier === 'pro' ? 'selected' : '' }}>Pro</option>
                            <option value="elite" {{ $organizer->tier === 'elite' ? 'selected' : '' }}>Elite</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Payout Frequency</label>
                        <select name="payout_frequency" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                            <option value="daily" {{ $organizer->payout_frequency === 'daily' ? 'selected' : '' }}>Daily Settlement</option>
                            <option value="weekly" {{ $organizer->payout_frequency === 'weekly' ? 'selected' : '' }}>Weekly Settlement</option>
                            <option value="monthly" {{ $organizer->payout_frequency === 'monthly' ? 'selected' : '' }}>Monthly Settlement</option>
                        </select>
                    </div>
                </div>
                <div>
                    <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Tax ID / TIN</label>
                    <input type="text" name="tax_id" value="{{ old('tax_id', $organizer->tax_id) }}"
                        class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                </div>
                <div>
                    <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Authorized Scanner / Staff Emails</label>
                    <textarea name="authorized_emails" rows="2" placeholder="Comma-separated emails"
                        class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">{{ old('authorized_emails', $organizer->authorized_emails) }}</textarea>
                </div>
                <div class="flex flex-wrap gap-6 pt-2">
                    <label class="flex items-center gap-2.5 text-xs text-zinc-200 cursor-pointer">
                        <input type="checkbox" name="is_verified" value="1" {{ $organizer->is_verified ? 'checked' : '' }} class="accent-orange-400 w-4 h-4">
                        <span class="font-bold uppercase tracking-wider">Verified Organizer Badge</span>
                    </label>
                    <label class="flex items-center gap-2.5 text-xs text-zinc-200 cursor-pointer">
                        <input type="checkbox" name="show_logo_in_ticket" value="1" {{ $organizer->show_logo_in_ticket ? 'checked' : '' }} class="accent-orange-400 w-4 h-4">
                        <span class="font-bold uppercase tracking-wider">Show Logo on Tickets</span>
                    </label>
                </div>
            </div>
        </div>

        {{-- Section 3: Payout Accounts & Settlement --}}
        <div class="space-y-4">
            <h3 class="text-orange-400 text-xs font-mono font-bold uppercase tracking-widest border-b border-white/10 pb-2">3. Payout & Settlement Details</h3>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div>
                    <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Mobile Money Number</label>
                    <input type="text" name="payout_mobile_money_number" value="{{ old('payout_mobile_money_number', $organizer->payout_mobile_money_number) }}"
                        class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                </div>
                <div>
                    <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Bank Name</label>
                    <input type="text" name="payout_bank_name" value="{{ old('payout_bank_name', $organizer->payout_bank_name) }}"
                        class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                </div>
                <div>
                    <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Bank Account Number</label>
                    <input type="text" name="payout_account_number" value="{{ old('payout_account_number', $organizer->payout_account_number) }}"
                        class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                </div>
                <div>
                    <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Account Holder Name</label>
                    <input type="text" name="payout_account_name" value="{{ old('payout_account_name', $organizer->payout_account_name) }}"
                        class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                </div>
            </div>
        </div>

        {{-- Section 4: Ticketing Branding, Social Links & Analytics Pixels --}}
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
            <div class="space-y-4">
                <h3 class="text-orange-400 text-xs font-mono font-bold uppercase tracking-widest border-b border-white/10 pb-2">4. Ticket Branding & Instructions</h3>
                <div>
                    <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Default Ticket Instructions</label>
                    <textarea name="ticket_instructions" rows="3" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">{{ old('ticket_instructions', $organizer->ticket_instructions) }}</textarea>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Custom Ticket Logo</label>
                        @if($organizer->ticket_custom_logo)
                            <img src="{{ asset('storage/'.$organizer->ticket_custom_logo) }}" class="h-10 rounded mb-1.5 border border-white/10">
                        @endif
                        <input type="file" name="ticket_custom_logo" accept="image/*" class="w-full text-xs text-zinc-400">
                    </div>
                    <div>
                        <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Custom Ticket Background</label>
                        @if($organizer->ticket_custom_background)
                            <img src="{{ asset('storage/'.$organizer->ticket_custom_background) }}" class="h-10 rounded mb-1.5 border border-white/10">
                        @endif
                        <input type="file" name="ticket_custom_background" accept="image/*" class="w-full text-xs text-zinc-400">
                    </div>
                </div>
            </div>

            <div class="space-y-4">
                <h3 class="text-orange-400 text-xs font-mono font-bold uppercase tracking-widest border-b border-white/10 pb-2">5. Socials & Tracking Pixels</h3>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Instagram URL</label>
                        <input type="text" name="instagram_url" value="{{ old('instagram_url', $organizer->instagram_url) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                    </div>
                    <div>
                        <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Twitter / X URL</label>
                        <input type="text" name="twitter_url" value="{{ old('twitter_url', $organizer->twitter_url) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                    </div>
                    <div>
                        <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Facebook URL</label>
                        <input type="text" name="facebook_url" value="{{ old('facebook_url', $organizer->facebook_url) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                    </div>
                    <div>
                        <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">LinkedIn URL</label>
                        <input type="text" name="linkedin_url" value="{{ old('linkedin_url', $organizer->linkedin_url) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                    </div>
                    <div>
                        <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Google Analytics ID</label>
                        <input type="text" name="google_analytics_id" value="{{ old('google_analytics_id', $organizer->google_analytics_id) }}" placeholder="G-XXXXXXXXXX" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                    </div>
                    <div>
                        <label class="block text-zinc-400 text-[11px] uppercase font-bold mb-1">Facebook Pixel ID</label>
                        <input type="text" name="facebook_pixel_id" value="{{ old('facebook_pixel_id', $organizer->facebook_pixel_id) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-sm text-white">
                    </div>
                </div>
            </div>
        </div>

        <div class="pt-4 border-t border-white/10 flex justify-between items-center">
            <span class="text-xs text-zinc-500">All overrides apply immediately across both Web and Mobile apps.</span>
            <button type="submit" class="px-8 py-2.5 bg-orange-400 hover:bg-orange-300 text-black font-bold rounded-lg uppercase text-xs transition">Save All Organizer Settings</button>
        </div>
    </form>

    {{-- TEAM MANAGEMENT + EVENTS + PAYOUTS --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {{-- Team Members --}}
        <div class="bg-green-400/10 border border-green-400/10 rounded-2xl p-5 space-y-4">
            <h3 class="text-xs font-mono font-bold uppercase tracking-widest text-orange-400">Organizer Team Members ({{ $organizer->members->count() }})</h3>
            <form action="{{ route('admin.organizers.members.add', $organizer->id) }}" method="POST" class="flex flex-wrap gap-2">
                @csrf
                <input type="email" name="email" required placeholder="User email to add..." class="flex-1 min-w-[180px] p-2 rounded-xl bg-black/50 border border-white/15 text-xs text-white">
                <select name="role" class="p-2 rounded-xl bg-black/50 border border-white/15 text-xs text-white">
                    <option value="editor">Editor</option>
                    <option value="finance">Finance</option>
                    <option value="support">Support</option>
                    <option value="owner">Owner</option>
                </select>
                <button class="px-4 py-2 rounded-lg bg-orange-400 text-black font-bold text-xs uppercase">Add</button>
            </form>

            <div class="space-y-2">
                @forelse($organizer->members as $member)
                    <div class="flex items-center justify-between gap-2 p-2.5 rounded-xl bg-black/40 border border-white/10 text-xs">
                        <div>
                            <div class="text-white font-semibold">{{ $member->user->first_name ?? 'User #'.$member->user_id }} {{ $member->user->last_name ?? '' }}</div>
                            <div class="text-zinc-500">{{ $member->user->email ?? '' }}</div>
                        </div>
                        <div class="flex items-center gap-2">
                            <form action="{{ route('admin.organizers.members.update', [$organizer->id, $member->id]) }}" method="POST" class="flex items-center gap-1">
                                @csrf @method('PUT')
                                <select name="role" onchange="this.form.submit()" class="p-1 rounded bg-zinc-900 border border-white/15 text-[11px] text-orange-400">
                                    @foreach(['owner','editor','finance','support'] as $r)
                                        <option value="{{ $r }}" {{ $member->role === $r ? 'selected' : '' }}>{{ ucfirst($r) }}</option>
                                    @endforeach
                                </select>
                            </form>
                            <form action="{{ route('admin.organizers.members.remove', [$organizer->id, $member->id]) }}" method="POST" onsubmit="return confirm('Remove this team member?')">
                                @csrf @method('DELETE')
                                <button class="text-red-400 hover:underline">Remove</button>
                            </form>
                        </div>
                    </div>
                @empty
                    <div class="text-zinc-500 text-xs">No team members assigned yet.</div>
                @endforelse
            </div>
        </div>

        {{-- Organizer Events --}}
        <div class="bg-green-400/10 border border-green-400/10 rounded-2xl p-5 space-y-4">
            <h3 class="text-xs font-mono font-bold uppercase tracking-widest text-orange-400">Organizer Events ({{ $organizer->events_count }})</h3>
            <div class="space-y-2 max-h-[340px] overflow-y-auto pr-1">
                @forelse($organizer->events as $ev)
                    <div class="flex items-center justify-between gap-2 p-2.5 rounded-lg bg-green-400/10 border border-green-400/15 text-xs">
                        <div class="min-w-0">
                            <div class="text-white font-semibold truncate">{{ $ev->event_name }}</div>
                            <div class="text-zinc-500">{{ optional($ev->event_date)->format('M d, Y') }} · {{ $ev->tickets_count }} tickets · {{ $ev->likes_count }} likes</div>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <a href="{{ route('admin.events.show', $ev->id) }}" class="text-orange-400 hover:underline">View</a>
                            <a href="{{ route('admin.events.edit', $ev->id) }}" class="text-blue-400 hover:underline">Edit</a>
                        </div>
                    </div>
                @empty
                    <div class="text-zinc-500 text-xs">No events created yet.</div>
                @endforelse
            </div>
        </div>
    </div>
</div>
@endsection
