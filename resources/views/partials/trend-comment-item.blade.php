@php
    $isReply = $isReply ?? false;
@endphp
<div id="comment-{{ $comment->id }}"
    class="{{ $isReply ? 'ml-6 bg-transparent border-t p-0 pt-2 border-orange-400 rounded-none' : 'p-2 bg-white/5 border border-orange-400/50' }} flex items-start gap-3 rounded-lg transition">

    <x-user-avatar :user="$comment->user" size="w-8.5 h-8.5 shrink-0 border-3 border-orange-400 rounded-full object-cover" />

    <div class="flex-1 min-w-0">
        <div class="flex justify-between items-center gap-2">
            <span class="text-orange-400 font-medium text-sm truncate">
                {{ $comment->user?->first_name ?? 'Unknown' }}
                {{ $comment->user?->last_name ?? '' }}
            </span>
            <span class="bg-orange-400/10 border border-orange-400/20 p-0.5 px-2 rounded-full text-white/50 text-[10px] font-mono whitespace-nowrap">{{ $comment->created_at->diffForHumans() }}</span>
        </div>

        <p class="text-white/80 text-[13px] break-all overflow-hidden w-full">
            {!! \App\Support\ContentFormatter::linkify($comment->comment) !!}
        </p>

        <div class="flex gap-2 mt-1 items-center text-xs text-white/60">

            @auth
                <button type="button" class="like-comment-btn flex items-center gap-1" data-comment="{{ $comment->id }}">
                    <i
                        class="fa-heart h-fit flex items-center text-orange-400 {{ $comment->likes->contains(fn($l) => (int) $l->user_id === (int) auth()->id()) ? 'fa-solid' : 'fa-regular' }}"></i>
                    <span class="like-count">{{ $comment->likes->count() }}</span>
                </button>
                @unless ($isReply)
                    <button type="button"
                        class="trend-reply-comment-btn p-0.5 px-1.5 rounded bg-orange-400 text-black text-[10px] font-mono hover:text-black/80 transition"
                        data-parent="{{ $comment->id }}"
                        data-label="Replying to {{ $comment->user?->first_name ?? 'comment' }}">
                        Reply
                    </button>
                @endunless
                @if ($comment->user_id === auth()->id())
                    <button type="button" class="delete-comment-btn p-0.5 px-1.5 rounded bg-red-500 text-[10px] font-mono text-white hover:text-red-200 transition"
                        data-comment="{{ $comment->id }}">
                        Delete
                    </button>
                @endif
            @else
                <span class="flex items-center gap-1">
                    <i class="fa-regular fa-heart h-fit"></i>
                    <span class="like-count">{{ $comment->likes->count() }}</span>
                </span>
            @endauth

        </div>

        @unless ($isReply)
            <div id="trend-comment-replies-{{ $comment->id }}" class="mt-3 space-y-2">
                @foreach ($comment->replies as $reply)
                    @include('partials.trend-comment-item', ['comment' => $reply, 'isReply' => true])
                @endforeach
            </div>
        @endunless
    </div>
</div>
