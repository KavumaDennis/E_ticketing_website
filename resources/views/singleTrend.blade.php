<x-layout>

    <section class="grid grid-cols-14 gap-5 p-5">
        <section class="col-span-14 lg:col-span-10 grid grid-cols-1 md:grid-cols-2 gap-5 w-full h-fit">
            <div class="h-[520px] flex flex-col gap-3 justify-between">
                <div class="p-0.5 w-fit rounded-3xl bg-orange-400 hover:text-orange-300 transition">
                    <a href="{{ route('trends') }}" class="flex items-center gap-1 ">
                        <div
                            class="size-8 rounded-[50%] bg-black/90 border border-green-400/10 flex items-center justify-center">
                            <i class="fa-solid fa-arrow-left text-orange-400/80"></i>
                        </div>
                        <p class="text-black/90 text-xs font-medium font-mono pr-1">Back to Trends</p>
                    </a>
                </div>
                <div class="flex gap-2 items-center">
                    <div
                        class="bg-green-400/10 border border-green-400/20 text-xs rounded-2xl p-1 text-orange-400/50 font-mono w-fit">
                        {{ $trend->event->event_name }}
                    </div>
                    <a href="{{ route('event.show', $trend->event->id) }}"
                        class="text-xs p-1 font-mono font-medium bg-orange-400 rounded-2xl w-fit text-black/90">
                        Event Details
                    </a>
                </div>


                <div
                    class="bg-green-400/10 border border-green-400/5 p-3 py-2 flex-1 flex flex-col justify-between rounded-2xl w-fit">
                    <h1 class="text-2xl font-medium text-orange-400/70 mb-4">{{ $trend->caption }}</h1>
                    <div class="flex gap-5 items-center text-sm font-mono font-bold text-white/40">
                        <div class="flex items-center gap-3 ">
                            <i class="fa-solid fa-user text-orange-400/80"></i>
                            <span>By {{ $trend->user?->first_name ?? 'Unknown' }}
                                {{ $trend->user?->last_name ?? '' }}</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <i class="fa-solid fa-calendar text-orange-400/80"></i>
                            <span>{{ $trend->created_at->format('M d, Y') }}</span>
                        </div>
                    </div>
                </div>
                {{-- Swiper CSS --}}
                <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swiper@11/swiper-bundle.min.css" />

                <div class="relative w-full h-[300px] overflow-hidden rounded-2xl group/media bg-black">
                    <div class="swiper mySwiper w-full h-full">
                        <div class="swiper-wrapper">
                            @if ($trend->media->count() > 0)
                                @foreach ($trend->media as $media)
                                    <div class="swiper-slide w-full h-full bg-black flex items-center justify-center">
                                        @if ($media->type === 'video')
                                            <video src="{{ asset('storage/' . $media->path) }}"
                                                class="w-full h-full object-cover" autoplay muted loop
                                                playsinline></video>
                                        @else
                                            <img src="{{ asset('storage/' . $media->path) }}" alt="{{ $trend->caption }}"
                                                class="w-full h-full object-cover">
                                        @endif
                                    </div>
                                @endforeach
                            @else
                                {{-- Fallback for legacy data --}}
                                <div class="swiper-slide w-full h-full bg-black flex items-center justify-center">
                                    @if ($trend->is_video)
                                        <video src="{{ $trend->first_media_url }}" class="w-full h-full object-cover"
                                            autoplay muted loop playsinline></video>
                                    @else
                                        <img src="{{ $trend->first_media_url }}" alt="{{ $trend->caption }}"
                                            class="w-full h-full object-cover">
                                    @endif
                                </div>
                            @endif
                        </div>
                        <div class="swiper-button-next text-xs text-orange-400"></div>
                        <div class="swiper-button-prev text-xs text-orange-400"></div>
                        <div class="swiper-pagination"></div>
                    </div>
                </div>

                {{-- Swiper JS --}}
                <script src="https://cdn.jsdelivr.net/npm/swiper@11/swiper-bundle.min.js"></script>
                <script>
                    var swiper = new Swiper(".mySwiper", {
                        navigation: {
                            nextEl: ".swiper-button-next",
                            prevEl: ".swiper-button-prev",
                        },
                        pagination: {
                            el: ".swiper-pagination",
                            clickable: true,
                        },
                        loop: true,
                    });
                </script>
            </div>

            <div
                class="relative bg-green-400/5 border border-green-400/5 rounded-2xl h-[520px] p-3 backdrop-blur-xl shadow-lg flex flex-col overflow-hidden">
                <div class="flex flex-col flex-1 min-h-0">
                    <div class="prose prose-invert max-w-none text-white/70 text-sm font-mono p-2">
                        <p id="trend-body-{{ $trend->id }}" class="overflow-hidden max-h-16">
                            {{ $trend->caption }}
                        </p>
                        <button id="trend-more-btn-{{ $trend->id }}"
                            class="text-orange-400 text-sm font-bold mt-1 hover:underline">
                            More
                        </button>
                    </div>

                    <div id="commentsList" class="flex flex-col gap-3 flex-1 min-h-0 overflow-y-auto mt-1 pr-1">

                        @forelse($trend->rootComments as $comment)
                            @include('partials.trend-comment-item', [
                                'comment' => $comment,
                                'isReply' => false,
                            ])
                        @empty
                            <div class="text-center text-white/40 text-sm py-6">
                                💬 No comments yet — be the first to comment
                            </div>
                        @endforelse
                    </div>
                </div>
                <div class="shrink-0 bg-black/85 bg-[url(/public/bg-img.png)] bg-cover bg-center bg-fixed bg-blend-multiply border border-green-400/30 backdrop-blur-[1px] rounded-xl p-2 w-full mt-2">
                    <div class="flex items-center justify-between">
                        <div class="flex gap-3 text-white items-center">
                            <button
                                class="trend-like-btn size-8 flex justify-center items-center rounded-lg bg-green-400/10 border border-green-400/20"
                                data-trend-id="{{ $trend->id }}"
                                data-is-liked="{{ isset($trend->is_liked) && $trend->is_liked ? 'true' : 'false' }}">
                                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20"
                                    viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                    stroke-linecap="round" stroke-linejoin="round"
                                    class="lucide lucide-heart-icon lucide-heart {{ isset($trend->is_liked) && $trend->is_liked ? 'text-red-500' : 'text-white/70' }}">
                                    <path
                                        d="M2 9.5a5.5 5.5 0 0 1 9.591-3.676.56.56 0 0 0 .818 0A5.49 5.49 0 0 1 22 9.5c0 2.29-1.5 4-3 5.5l-5.492 5.313a2 2 0 0 1-3 .019L5 15c-1.5-1.5-3-3.2-3-5.5" />
                                </svg>
                            </button>

                            <button id="comment_btn" onclick="openCommentInput()">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                    viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                    stroke-linecap="round" stroke-linejoin="round"
                                    class="lucide lucide-message-circle-icon lucide-message-circle">
                                    <path
                                        d="M2.992 16.342a2 2 0 0 1 .094 1.167l-1.065 3.29a1 1 0 0 0 1.236 1.168l3.413-.998a2 2 0 0 1 1.099.092 10 10 0 1 0-4.777-4.719" />
                                </svg>
                            </button>
                            <button type="button" class="share-btn"
                                data-share-url="{{ route('trends.show', $trend->id) }}"
                                data-share-title="{{ $trend->caption }}"
                                data-share-text="See this trend on Akavaako"
                                title="Share trend">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24"
                                    viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                    stroke-linecap="round" stroke-linejoin="round"
                                    class="lucide lucide-share-icon lucide-share">
                                    <path d="M12 2v13" />
                                    <path d="m16 6-4-4-4 4" />
                                    <path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8" />
                                </svg>
                            </button>
                        </div>

                        <div class="flex gap-1 items-center text-sm text-orange-400 font-medium px-3 ">
                            <span class=" trend-likes-count" data-trend-id="{{ $trend->id }}">
                                {{ $trend->likes_count ?? 0 }}
                            </span>
                            <span>Likes</span>
                        </div>

                    </div>

                    {{-- Comment Input --}}
                    @auth
                        <div id="write_comment" class="hidden">
                            <div class="mt-2">
                                <p id="trend-reply-hint" class="hidden text-[10px] text-orange-400/80 mb-2 font-mono"></p>
                                <form id="commentForm" data-trend="{{ $trend->id }}" method="POST"
                                    action="{{ route('trends.comment', $trend->id) }}"
                                    class="flex flex-wrap items-center gap-2 h-full">
                                    @csrf
                                    <input type="hidden" name="parent_id" id="trend-comment-parent-id" value="">
                                    <input type="text" name="comment" maxlength="500" placeholder="Add a comment..."
                                        class="flex-1 min-w-[140px] p-3 py-2.5 rounded-lg bg-white/5 outline outline-white/20 backdrop-blur-4xl text-orange-400/70 text-sm font-semibold placeholder-orange-400/70" />
                                    <button type="button" id="trend-comment-cancel-reply"
                                        class="hidden px-2 text-[10px] text-white/40 hover:text-orange-400 uppercase">Cancel
                                        reply</button>
                                    <button type="submit"
                                        class="px-3 py-3 w-fit bg-orange-400 text-black text-center rounded-lg flex items-center justify-center gap-2 hover:text-white duration-150 transition-colors text-[10px] font-bold uppercase h-full">
                                        comment
                                    </button>
                                </form>
                            </div>
                        </div>
                    @else
                        <div class="text-center text-sm text-white/50 py-4">
                            <a href="{{ route('login') }}" class="text-orange-400 hover:underline">
                                Log in
                            </a> to join the conversation
                        </div>
                    @endauth
                </div>
            </div>
        </section>

        <section class="col-span-14 lg:col-span-4  w-full">
            <div class="flex flex-col h-full justify-between gap-3">
                <h1 class="text-xs p-1 font-mono font-medium bg-orange-400 rounded-2xl w-fit text-black/90">
                    Explore More Trends
                </h1>
                <div class="flex flex-col justify-between gap-3 flex-1">
                    @foreach ($randomTrends as $randTrend)
                        <a href="{{ route('trends.show', $randTrend->id) }}"
                            class="flex items-center gap-3 h-fit p-2 bg-green-400/10 border border-green-400/5 rounded-xl hover:border-orange-400/30 transition">
                            @if ($randTrend->is_video)
                                <video src="{{ $randTrend->first_media_url }}"
                                    class="w-20 h-16 rounded-md object-cover" autoplay muted loop playsinline></video>
                            @else
                                <img src="{{ $randTrend->first_media_url }}"
                                    class="w-20 h-16 rounded-md object-cover" alt="{{ $randTrend->caption }}">
                            @endif
                            <div class="flex flex-col">
                                <h2 class="text-white/80 font-medium text-sm">{{ $randTrend->caption }}</h2>
                                <p class="text-orange-400/60 text-xs">{{ Str::limit($randTrend->caption, 45) }}</p>
                            </div>
                        </a>
                    @endforeach
                </div>
            </div>

        </section>
    </section>


</x-layout>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script>
    // Utility: escape HTML
    function escapeHtml(text) {
        return $('<div>').text(text).html();
    }

    // Get CSRF token from meta tag
    const csrfToken = $('meta[name="csrf-token"]').attr('content');



    // Submit comment
    $(document).on('submit', '#commentForm', function(e) {
        e.preventDefault();

        const form = $(this);
        const trendId = form.data('trend');
        const input = form.find('input[name="comment"]');
        const comment = input.val().trim();
        const btn = form.find('button[type="submit"]');



        if (!comment) return;

        btn.prop('disabled', true).text('Posting...');

        const parentRaw = $('#trend-comment-parent-id').val();

        $.ajax({
            url: `/trends/${trendId}/comment`,
            method: 'POST',
            data: Object.assign({
                comment,
                _token: csrfToken
            }, parentRaw ? {
                parent_id: parentRaw
            } : {}),
            success(res) {
                input.val('');
                if (res.html) {
                    if (res.parent_id) {
                        const box = $(`#trend-comment-replies-${res.parent_id}`);
                        if (box.length) box.append(res.html);
                    } else {
                        $('#commentsList').prepend(res.html);
                    }
                }
                $('#trend-comment-parent-id').val('');
                $('#trend-reply-hint').addClass('hidden').text('');
                $('#trend-comment-cancel-reply').addClass('hidden');
            },
            error(xhr) {
                if (xhr.status === 401) {
                    alert('Please log in to comment.');
                } else {
                    alert('Error posting comment.');
                }
            },
            complete() {
                btn.prop('disabled', false).text('Post');
            }
        });
    });

    $(document).on('click', '.trend-reply-comment-btn', function() {
        const el = $(this);
        $('#trend-comment-parent-id').val(el.data('parent'));
        $('#trend-reply-hint').removeClass('hidden').text(el.data('label') || 'Replying…');
        $('#trend-comment-cancel-reply').removeClass('hidden');
        $('#write_comment').removeClass('hidden');
    });

    $('#trend-comment-cancel-reply').on('click', function() {
        $('#trend-comment-parent-id').val('');
        $('#trend-reply-hint').addClass('hidden').text('');
        $(this).addClass('hidden');
    });

    // Like comment
    $(document).on('click', '.like-comment-btn', function() {
        const btn = $(this);
        const commentId = btn.data('comment');

        $.post(`/trends/comment/${commentId}/like`, {
                _token: csrfToken
            })
            .done(res => {
                btn.find('.like-count').text(res.likes_count);
                btn.find('i')
                    .toggleClass('fa-regular', !res.liked)
                    .toggleClass('fa-solid', res.liked);
            })
            .fail(xhr => {
                if (xhr.status === 401) {
                    alert('Login required to like comments.');
                }
            });
    });

    // Delete comment
    $(document).on('click', '.delete-comment-btn', function() {
        if (!confirm('Delete this comment?')) return;

        const commentId = $(this).data('comment');

        $.ajax({
            url: `/trends/comment/${commentId}`,
            method: 'DELETE',
            data: {
                _token: csrfToken
            },
            success() {
                $(`#comment-${commentId}`).fadeOut(200, function() {
                    $(this).remove();
                });
            },
            error(xhr) {
                if (xhr.status === 401) {
                    alert('Login required to delete comments.');
                } else if (xhr.status === 403) {
                    alert('You can only delete your own comments.');
                } else {
                    alert('Error deleting comment.');
                }
            }
        });
    });



    document.addEventListener('DOMContentLoaded', () => {
        const body = document.getElementById('trend-body-{{ $trend->id }}');
        const btn = document.getElementById('trend-more-btn-{{ $trend->id }}');

        btn.addEventListener('click', () => {
            if (body.classList.contains('max-h-16')) {
                body.classList.remove('max-h-16', 'overflow-hidden');
                btn.textContent = 'Less';
            } else {
                body.classList.add('max-h-16', 'overflow-hidden');
                btn.textContent = 'More';
            }
        });
    });

    document.addEventListener('DOMContentLoaded', () => {
        window.openCommentInput = function() {
            if (write_comment.classList.contains('hidden')) {
                write_comment.classList.toggle('hidden')
            } else {
                write_comment.classList.add('hidden')
            }
        }

    })
</script>
