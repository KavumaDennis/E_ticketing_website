@extends('layouts.admin')

@section('title', 'Manage FAQs')

@section('content')
<div class="bg-green-400/5 border border-zinc-800 p-6">
    <div class="flex justify-between items-center mb-6">
        <h2 class="text-lg font-bold text-orange-400/80">Frequently Asked Questions</h2>
        <button onclick="document.getElementById('addFaqModal').classList.remove('hidden')" class="px-4 py-1.5 bg-orange-400 text-black text-[10px] font-bold rounded-lg uppercase hover:bg-orange-300 transition-colors">
            Add New FAQ
        </button>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-left">
            <thead>
                <tr class="border-b border-zinc-800 text-zinc-500 text-xs uppercase">
                    <th class="px-4 py-3 font-medium">Question</th>
                    <th class="px-4 py-3 font-medium">Answer</th>
                    <th class="px-4 py-3 font-medium text-right">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y-3 divide-zinc-800/50">
                @foreach($faqs as $faq)
                <tr class="text-sm text-zinc-300 hover:bg-white/5 transition-colors">
                    <td class="px-4 py-4 font-medium">{{ Str::limit($faq->question, 50) }}</td>
                    <td class="px-4 py-4 text-zinc-500">{{ Str::limit($faq->answer, 80) }}</td>
                    <td class="px-4 py-4 text-right">
                        <div class="flex justify-end gap-2">
                            <button onclick="editFaq({{ json_encode($faq) }})" class="p-2 px-3 border border-white/10 bg-blue-500/10 text-blue-400 rounded-lg hover:bg-blue-500/20 transition-all">
                                <i class="fas fa-edit"></i>
                            </button>
                            <form action="{{ route('admin.faqs.delete', $faq) }}" method="POST" onsubmit="return confirm('Delete this FAQ?')">
                                @csrf
                                @method('DELETE')
                                <button class="p-2 px-3 border border-white/10 bg-red-500/10 text-red-500 rounded-lg hover:bg-red-500/20 transition-all">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </form>
                        </div>
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="mt-6">
        {{ $faqs->links() }}
    </div>
</div>

<!-- Add Modal -->
<div id="addFaqModal" class="hidden fixed inset-0 bg-black/70 backdrop-blur-sm flex items-center justify-center z-50 p-4">
    <div class="bg-[#08170f] border border-emerald-400/20 rounded-3xl w-full max-w-lg p-6 shadow-2xl relative">
        <button onclick="this.closest('#addFaqModal').classList.add('hidden')" class="absolute top-5 right-5 text-zinc-500 hover:text-white">
            <i class="fas fa-times text-lg"></i>
        </button>
        <h3 class="text-lg font-semibold mb-4 text-white">New FAQ</h3>
        <form action="{{ route('admin.faqs.store') }}" method="POST">
            @csrf
            <div class="space-y-4">
                <div class="flex flex-col gap-1.5">
                    <label class="text-zinc-400 font-medium text-xs">Question</label>
                    <input type="text" name="question" required class="w-full p-2.5 text-sm">
                </div>
                <div class="flex flex-col gap-1.5">
                    <label class="text-zinc-400 font-medium text-xs">Answer</label>
                    <textarea name="answer" rows="4" required class="w-full p-2.5 text-sm"></textarea>
                </div>
                <button type="submit" class="px-5 py-2.5 bg-orange-500 hover:bg-orange-400 text-zinc-950 rounded-xl text-xs font-semibold transition">Save FAQ</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Modal -->
<div id="editFaqModal" class="hidden fixed inset-0 bg-black/70 backdrop-blur-sm flex items-center justify-center z-50 p-4">
    <div class="bg-[#08170f] border border-emerald-400/20 rounded-3xl w-full max-w-lg p-6 shadow-2xl relative">
        <button onclick="this.closest('#editFaqModal').classList.add('hidden')" class="absolute top-5 right-5 text-zinc-500 hover:text-white">
            <i class="fas fa-times text-lg"></i>
        </button>
        <h3 class="text-lg font-semibold mb-4 text-white">Edit FAQ</h3>
        <form id="editFaqForm" method="POST">
            @csrf
            @method('PUT')
            <div class="space-y-4">
                <div>
                    <label class="text-zinc-400 font-medium text-xs block mb-1.5">Question</label>
                    <input type="text" name="question" id="edit_question" required class="w-full p-2.5 text-sm">
                </div>
                <div>
                    <label class="text-zinc-400 font-medium text-xs block mb-1.5">Answer</label>
                    <textarea name="answer" id="edit_answer" rows="4" required class="w-full p-2.5 text-sm"></textarea>
                </div>
                <button type="submit" class="px-5 py-2.5 bg-orange-500 hover:bg-orange-400 text-zinc-950 rounded-xl text-xs font-semibold transition">Update FAQ</button>
            </div>
        </form>
    </div>
</div>

@push('scripts')
<script>
    function editFaq(faq) {
        document.getElementById('edit_question').value = faq.question;
        document.getElementById('edit_answer').value = faq.answer;
        document.getElementById('editFaqForm').action = `/admin/faqs/${faq.id}`;
        document.getElementById('editFaqModal').classList.remove('hidden');
    }

</script>
@endpush
@endsection
