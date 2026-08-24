@extends('layouts.admin')

@section('title', 'Payout Management')

@section('content')
    <div class="space-y-6">


        {{-- Payout Requests Table --}}
        <div class="bg-green-400/10 border-zinc-800 overflow-hidden border">
            <div class="p-3 border-b border-zinc-800 flex justify-between items-center">
                <div>
                    <h2 class="text-xl font-bold text-white uppercase tracking-tighter">Pending Payouts</h2>

                </div>
                <div class="flex items-center gap-5">
                    <div
                        class="bg-orange-400/10 px-4 py-1.5 rounded-lg border border-orange-400/20 text-orange-400 text-[10px] font-bold uppercase tracking-widest">
                        UGX {{ number_format($requests->where('status', 'pending')->sum('amount')) }}
                    </div>
                    <div class="text-xs text-zinc-600">{{ $requests->where('status', 'pending')->count() }} active
                        requests
                    </div>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left">
                    <thead class="bg-orange-400 text-black/90 font-mono text-xs uppercase font-medium">
                        <tr>
                            <th class="px-6 py-4">Organizer</th>
                            <th class="px-6 py-4">Amount</th>
                            <th class="px-6 py-4">Method</th>
                            <th class="px-6 py-4">Requested At</th>
                            <th class="px-6 py-4">Status</th>
                            <th class="px-6 py-4 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse($requests as $req)
                            <tr class="hover:bg-zinc-800/50 transition-colors">
                                <td class="px-6 py-4">
                                    <div class="font-medium text-white">{{ $req->organizer->business_name }}</div>
                                    <div class="text-xs text-zinc-500">{{ $req->organizer->business_email }}</div>
                                </td>
                                <td class="px-6 py-4 text-white font-mono">UGX {{ number_format($req->amount) }}</td>
                                <td class="px-6 py-4">
                                    <div class="text-xs text-zinc-400 uppercase">{{ $req->payment_method }}</div>
                                    <div class="text-xs text-zinc-500">{{ $req->payment_details }}</div>
                                </td>
                                <td class="px-6 py-4 text-zinc-500 text-sm">{{ $req->created_at->format('M d, Y') }}</td>
                                <td class="px-6 py-4">
                                    @php
                                        $statusClasses = [
                                            'pending' => 'bg-yellow-500/10 text-yellow-400 border-yellow-500/20',
                                            'processing' => 'bg-orange-500/10 text-orange-400 border-orange-500/20',
                                            'completed' => 'bg-green-500/10 text-green-400 border-green-500/20',
                                            'rejected' => 'bg-red-500/10 text-red-400 border-red-500/20',
                                        ];
                                    @endphp
                                    <span
                                        class="px-2 py-1 text-xs rounded border {{ $statusClasses[$req->status] ?? 'bg-zinc-800 text-zinc-400 border-zinc-700' }}">
                                        {{ ucfirst($req->status) }}
                                    </span>
                                </td>
                                <td class="px-6 py-4 text-right">
                                    @if ($req->status === 'pending')
                                        <div x-data="{ open: false }" class="inline-block relative">
                                            <button @click="open = !open"
                                                class="text-orange-400 hover:text-orange-300 text-sm font-medium">Process</button>

                                            {{-- Simple Action Modal --}}
                                            <div x-show="open" x-cloak @click.away="open = false"
                                                class="fixed inset-0 bg-black/60 flex items-center justify-center z-50 p-4">
                                                <div
                                                    class="bg-black/85 bg-[url(/public/bg-img.png)] bg-cover bg-center bg-fixed  bg-blend-multiply border-t-4 border-t-orange-400 border border-green-400/30 backdrop-blur-[1px]  p-6 w-full max-w-md text-left shadow-2xl">
                                                    <h3 class="text-lg font-bold text-white mb-4">Process Payout Request
                                                    </h3>
                                                    <form action="{{ route('admin.payouts.update-status', $req->id) }}"
                                                        method="POST">
                                                        @csrf
                                                        <div class="mb-4">
                                                            <label
                                                                class="block text-sm font-medium text-zinc-400 mb-2">Action</label>
                                                            <select name="status"
                                                                class="p-3 w-full rounded-xl bg-white/5 outline outline-white/20 backdrop-blur-4xl text-orange-400/70 text-sm font-semibold placeholder-orange-400/70 focus:outline-orange-500">
                                                                <option value="processing">Mark as Processing</option>
                                                                <option value="completed">Mark as Paid (Completed)</option>
                                                                <option value="rejected">Reject Request</option>
                                                            </select>
                                                        </div>
                                                        <div class="mb-6">
                                                            <label
                                                                class="block text-sm font-medium text-zinc-400 mb-2">Internal
                                                                Note</label>
                                                            <textarea name="admin_note" rows="3"
                                                                class="p-3 w-full rounded-xl bg-white/5 outline outline-white/20 backdrop-blur-4xl text-orange-400/70 text-sm font-semibold placeholder-orange-400/70 focus:outline-orange-500"
                                                                placeholder="Transaction ID, reason for rejection, etc."></textarea>
                                                        </div>
                                                        <div class="flex justify-end gap-3">
                                                            <button type="button" @click="open = false"
                                                                class="px-4 py-2 rounded-lg bg-white/20 border border-white/50 text-white text-[10px] font-bold uppercase tracking-wider hover:bg-orange-300 transition-all text-center">Cancel</button>
                                                            <button type="submit"
                                                                class="px-4 py-2 rounded-lg bg-orange-400 text-black text-[10px] font-bold uppercase tracking-wider hover:bg-orange-300 transition-all text-center">Confirm</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
                                    @else
                                        <span class="text-zinc-600 text-xs italic">Processed</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-6 py-12 text-center text-zinc-500 italic">No payout requests
                                    found</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="p-4 border-t border-zinc-800">
                {{ $requests->links() }}
            </div>
        </div>
    </div>
@endsection
