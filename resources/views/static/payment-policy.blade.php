@section('title', 'Payment Policy | Akavaako')
@section('meta_description', 'Akavaako payment policy for Flutterwave checkout, ticket confirmation, and organizer payouts.')

<x-layout>
    <section class="p-5 max-w-4xl mx-auto">
        <h1 class="text-4xl text-white/80 mb-4">Payment Policy</h1>
        <div class="space-y-4 text-white/60 font-mono text-sm leading-relaxed">
            <p>Akavaako supports ticket checkout through Flutterwave.</p>
            <p>Tickets are issued after a payment provider confirms a successful transaction. Pending or failed payments do not generate valid tickets.</p>
            <p>Service fees and supported currencies are shown during checkout before payment confirmation.</p>
            <p>Organizer payouts are reviewed against confirmed ticket sales, payout requests, and the organizer account details saved in the dashboard.</p>
        </div>
    </section>
</x-layout>
