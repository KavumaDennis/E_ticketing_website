<x-layout>
    <div class="max-w-4xl mx-auto p-10">
        <h1 class="text-3xl font-bold text-white mb-8 text-center">Boost Your Event: {{ $event->event_name }}</h1>
        <p class="text-white/60 text-center mb-10">Increase your event visibility and reach more buyers by boosting it to the top of search results and trends.</p>

        <form action="{{ route('boost.init', $event->id) }}" method="POST">
            @csrf
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-10">
                @foreach($plans as $plan => $price)
                <label class="relative block bg-green-400/10 border border-white/10 p-6 cursor-pointer transition group hover:border-orange-400 peer-checked:border-orange-400 peer-checked:bg-orange-400/10">
                    <input type="radio" name="plan" value="{{ $plan }}" class="hidden peer" {{ $loop->first ? 'checked' : '' }}>
                    <div class="text-white/90 peer-checked:text-orange-400">
                        <h3 class="text-xl font-bold text-white group-hover:text-orange-400 peer-checked:text-orange-400">{{ str_replace('_', ' ', ucfirst($plan)) }}</h3>
                        <p class="text-2xl font-mono text-white mt-4 peer-checked:text-orange-400">UGX {{ number_format($price) }}</p>
                    </div>
                    <div class="pointer-events-none absolute inset-0 ring-0 ring-orange-400/50 peer-checked:ring-2"></div>
                </label>
                @endforeach
            </div>

            <div class="bg-green-400/10 border border-white/10 p-8 shadow-xl">
                <h3 class="text-xl font-bold text-white mb-6">Payment Method</h3>
                
                <div class="space-y-4">
                    <label class="flex items-center space-x-3 text-white cursor-pointer">
                        <input type="radio" name="payment_method" value="flutterwave" checked class="form-radio text-orange-400 focus:ring-orange-400">
                        <span>Flutterwave (Card / Bank / Mobile Money)</span>
                    </label>
                </div>

                <button type="submit" class="mt-8 w-full p-3 bg-black/80 border border-orange-400/70 rounded-3xl text-center text-[11px] uppercase tracking-widest text-orange-400 font-bold font-mono hover:bg-green-400/10 transition-all">
                    Confirm & Pay
                </button>
            </div>
        </form>
    </div>
</x-layout>
