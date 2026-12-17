@extends('layouts.admin')

@section('title', 'Edit Event — ' . $event->event_name)

@section('content')
<div class="max-w-5xl mx-auto">
    <form action="{{ route('admin.events.update', $event->id) }}" method="POST" enctype="multipart/form-data"
        class="bg-green-400/10 border border-green-400/10 rounded-2xl p-6 space-y-6">
        @csrf
        @method('PUT')

        <div class="flex items-center justify-between border-b border-white/10 pb-4">
            <div>
                <h2 class="text-lg font-bold text-white">Edit Event #{{ $event->id }}</h2>
                <p class="text-xs text-zinc-400">Changes immediately sync to both Mobile and Web listings.</p>
            </div>
            <a href="{{ route('admin.events.show', $event->id) }}" class="px-4 py-2 rounded-xl bg-white/5 border border-white/15 text-xs text-zinc-300">← Back to Event</a>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
            <div>
                <label class="block text-[11px] uppercase text-zinc-400 font-bold mb-1">Event Name</label>
                <input type="text" name="event_name" value="{{ old('event_name', $event->event_name) }}" required class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
            </div>
            <div>
                <label class="block text-[11px] uppercase text-zinc-400 font-bold mb-1">Category</label>
                <input type="text" name="category" value="{{ old('category', $event->category) }}" required class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
            </div>
            <div>
                <label class="block text-[11px] uppercase text-zinc-400 font-bold mb-1">Assigned Organizer</label>
                <select name="organizer_id" required class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
                    @foreach($organizers as $org)
                        <option value="{{ $org->id }}" {{ (int) old('organizer_id', $event->organizer_id) === (int) $org->id ? 'selected' : '' }}>
                            {{ $org->business_name }} ({{ $org->business_email }})
                        </option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-[11px] uppercase text-zinc-400 font-bold mb-1">Venue</label>
                <input type="text" name="venue" value="{{ old('venue', $event->venue) }}" required class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
            </div>
            <div>
                <label class="block text-[11px] uppercase text-zinc-400 font-bold mb-1">Location / Address</label>
                <input type="text" name="location" value="{{ old('location', $event->location) }}" required class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-[11px] uppercase text-zinc-400 font-bold mb-1">City</label>
                    <input type="text" name="city" value="{{ old('city', $event->city) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
                </div>
                <div>
                    <label class="block text-[11px] uppercase text-zinc-400 font-bold mb-1">Country</label>
                    <input type="text" name="country" value="{{ old('country', $event->country) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
                </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-[11px] uppercase text-zinc-400 font-bold mb-1">Latitude</label>
                    <input type="number" step="any" name="latitude" value="{{ old('latitude', $event->latitude) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
                </div>
                <div>
                    <label class="block text-[11px] uppercase text-zinc-400 font-bold mb-1">Longitude</label>
                    <input type="number" step="any" name="longitude" value="{{ old('longitude', $event->longitude) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
                </div>
            </div>
            <div class="grid grid-cols-3 gap-3">
                <div>
                    <label class="block text-[11px] uppercase text-zinc-400 font-bold mb-1">Event Date</label>
                    <input type="date" name="event_date" value="{{ old('event_date', optional($event->event_date)->format('Y-m-d')) }}" required class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
                </div>
                <div>
                    <label class="block text-[11px] uppercase text-zinc-400 font-bold mb-1">Start Time</label>
                    <input type="text" name="start_time" value="{{ old('start_time', $event->start_time) }}" required class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
                </div>
                <div>
                    <label class="block text-[11px] uppercase text-zinc-400 font-bold mb-1">End Time</label>
                    <input type="text" name="end_time" value="{{ old('end_time', $event->end_time) }}" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">
                </div>
            </div>
        </div>

        {{-- TICKETING PRICING & QUANTITIES --}}
        <div class="border-t border-white/10 pt-4">
            <h3 class="text-xs font-mono font-bold uppercase text-orange-400 mb-3">Ticketing Pricing & Capacities</h3>
            <div class="grid grid-cols-2 md:grid-cols-6 gap-3 text-xs">
                <div><label class="block text-zinc-400 mb-1">Regular Price</label><input type="number" min="0" name="regular_price" value="{{ old('regular_price', $event->regular_price) }}" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white"></div>
                <div><label class="block text-zinc-400 mb-1">Regular Qty</label><input type="number" min="0" name="regular_quantity" value="{{ old('regular_quantity', $event->regular_quantity) }}" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white"></div>
                <div><label class="block text-zinc-400 mb-1">VIP Price</label><input type="number" min="0" name="vip_price" value="{{ old('vip_price', $event->vip_price) }}" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white"></div>
                <div><label class="block text-zinc-400 mb-1">VIP Qty</label><input type="number" min="0" name="vip_quantity" value="{{ old('vip_quantity', $event->vip_quantity) }}" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white"></div>
                <div><label class="block text-zinc-400 mb-1">VVIP Price</label><input type="number" min="0" name="vvip_price" value="{{ old('vvip_price', $event->vvip_price) }}" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white"></div>
                <div><label class="block text-zinc-400 mb-1">VVIP Qty</label><input type="number" min="0" name="vvip_quantity" value="{{ old('vvip_quantity', $event->vvip_quantity) }}" class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white"></div>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
            <div>
                <label class="block text-[11px] uppercase text-zinc-400 font-bold mb-1">Description</label>
                <textarea name="description" rows="4" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">{{ old('description', $event->description) }}</textarea>
            </div>
            <div>
                <label class="block text-[11px] uppercase text-zinc-400 font-bold mb-1">Ticket Instructions</label>
                <textarea name="ticket_instructions" rows="4" class="w-full p-2.5 rounded-xl bg-black/50 border border-white/15 text-white">{{ old('ticket_instructions', $event->ticket_instructions) }}</textarea>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 items-end border-t border-white/10 pt-4 text-xs">
            <label class="flex items-center gap-2 text-zinc-200 font-bold uppercase">
                <input type="checkbox" name="is_boosted" value="1" {{ old('is_boosted', $event->is_boosted) ? 'checked' : '' }} class="accent-orange-400 w-4 h-4">
                Boost Event (Featured)
            </label>
            <div>
                <label class="block text-zinc-400 uppercase font-bold mb-1">Boosted Until</label>
                <input type="datetime-local" name="boosted_until" value="{{ old('boosted_until', $event->boosted_until ? $event->boosted_until->format('Y-m-d\TH:i') : '') }}"
                    class="w-full p-2 rounded-xl bg-black/50 border border-white/15 text-white">
            </div>
            <div>
                <label class="block text-zinc-400 uppercase font-bold mb-1">Replace Cover Image</label>
                <input type="file" name="event_image" accept="image/*" class="w-full text-zinc-400">
            </div>
        </div>

        <div class="flex justify-end gap-3 pt-4 border-t border-white/10">
            <a href="{{ route('admin.events.show', $event->id) }}" class="px-5 py-2.5 rounded-xl bg-white/5 text-zinc-400 text-xs uppercase font-bold">Cancel</a>
            <button type="submit" class="px-8 py-2.5 rounded-xl bg-orange-400 hover:bg-orange-300 text-black text-xs uppercase font-bold">Save Event Changes</button>
        </div>
    </form>
</div>
@endsection
