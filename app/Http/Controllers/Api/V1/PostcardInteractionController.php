<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\PostcardResource;
use App\Models\Notification;
use App\Models\Postcard;
use App\Models\PostcardComment;
use App\Models\PostcardRepost;
use App\Models\PostcardView;
use App\Services\PostcardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PostcardInteractionController extends ApiController
{
    public function __construct(private readonly PostcardService $postcards)
    {
    }

    /**
     * "Keep the Night Alive": extend an active non-recap PostCard's lifetime by +$minutes
     * up to a 3-hour cap from creation. Returns actual minutes added (0 if already capped/recap).
     */
    private function extendLifetime(Postcard $postcard, int $minutes = 10): int
    {
        if ($postcard->is_recap || ($postcard->kind ?? 'postcard') !== 'postcard' || ! $postcard->expires_at) {
            return 0;
        }
        $cap = ($postcard->created_at ?? now())->copy()->addHours(3);
        if ($postcard->expires_at->greaterThanOrEqualTo($cap)) {
            return 0;
        }
        $next = $postcard->expires_at->copy()->addMinutes($minutes);
        if ($next->greaterThan($cap)) {
            $next = $cap;
        }
        $added = (int) max(0, $postcard->expires_at->diffInMinutes($next));
        if ($added > 0) {
            $postcard->expires_at = $next;
            $postcard->save();
        }
        return $added;
    }

    public function like(Request $request, Postcard $postcard): JsonResponse
    {
        $user = $request->user();

        if ($postcard->trashed() || $postcard->isExpired()) {
            return $this->notFound('Postcard not found.');
        }

        $this->abortUnless($this->postcards->canView($postcard, $user), 'You are not authorized to view this postcard.');

        $like = $postcard->likes()->where('user_id', $user->id)->first();

        if ($like) {
            $like->delete();
            $status = 'unliked';
        } else {
            $postcard->likes()->create(['user_id' => $user->id]);
            $status = 'liked';

            if ((int) $postcard->user_id !== (int) $user->id && $postcard->user) {
                Notification::record(
                    'postcard_like',
                    $postcard->user,
                    'New like',
                    trim(($user->first_name ?? '').' '.($user->last_name ?? '')).' liked your postcard.',
                    $postcard,
                    $user,
                    ['postcard_id' => (int) $postcard->id, 'caption' => $postcard->caption, 'image' => $postcard->first_media_url ?: null]
                );
            }
        }

        $likesCount = (int) $postcard->likes()->count();
        $extendedMinutes = 0;
        if ($status === 'liked' && $likesCount > 0 && $likesCount % 5 === 0) {
            $extendedMinutes = $this->extendLifetime($postcard, 10);
        }

        return $this->ok('Postcard like toggled.', [
            'status' => $status,
            'likes_count' => $likesCount,
            'is_liked' => $status === 'liked',
            'expires_at' => optional($postcard->expires_at)->toIso8601String(),
            'extended_minutes' => $extendedMinutes,
        ]);
    }

    public function comments(Request $request, Postcard $postcard): JsonResponse
    {
        $viewer = $request->user();

        if ($postcard->trashed() || $postcard->isExpired()) {
            return $this->notFound('Postcard not found.');
        }

        $this->abortUnless($this->postcards->canView($postcard, $viewer), 'You are not authorized to view this postcard.');

        $blockedIds = [];
        if ($viewer) {
            $iBlocked = \Illuminate\Support\Facades\DB::table('user_blocks')->where('blocker_id', $viewer->id)->pluck('blocked_id')->all();
            $blockedMe = \Illuminate\Support\Facades\DB::table('user_blocks')->where('blocked_id', $viewer->id)->pluck('blocker_id')->all();
            $blockedIds = array_values(array_unique(array_map('intval', array_merge($iBlocked, $blockedMe))));
        }

        $query = $postcard->rootComments()
            ->withCount('likes')
            ->with([
                'user',
                'likes',
                'replies' => function ($q) use ($blockedIds) {
                    if (! empty($blockedIds)) {
                        $q->whereNotIn('user_id', $blockedIds);
                    }
                    $q->with(['user', 'likes']);
                },
            ]);

        if (! empty($blockedIds)) {
            $query->whereNotIn('user_id', $blockedIds);
        }

        $sort = strtolower((string) $request->input('sort', 'newest'));
        if ($sort === 'top') {
            $query->reorder()->orderByDesc('likes_count')->orderByDesc('created_at');
        } else {
            $query->reorder()->orderByDesc('created_at');
        }

        $comments = $query->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($comments, 'Comments retrieved successfully.', [
            'comments' => PostcardResource::tree($comments->items(), $viewer),
        ]);
    }

    public function comment(Request $request, Postcard $postcard): JsonResponse
    {
        $user = $request->user();

        if ($postcard->trashed() || $postcard->isExpired()) {
            return $this->notFound('Postcard not found.');
        }

        $this->abortUnless($this->postcards->canView($postcard, $user), 'You are not authorized to view this postcard.');

        $validated = $request->validate([
            'comment' => 'required|string|max:500',
            'parent_id' => 'nullable|integer',
        ]);

        $parentId = $validated['parent_id'] ?? null;
        $repliedComment = null;
        if ($parentId) {
            $repliedComment = PostcardComment::where('postcard_id', $postcard->id)
                ->with('user')
                ->find($parentId);

            if (! $repliedComment) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid parent comment.',
                    'errors' => ['parent_id' => ['Invalid parent comment.']],
                ], 422);
            }

            // Keep threading to 1 level: replying to a reply attaches under its root comment.
            $parentId = $repliedComment->parent_id ? (int) $repliedComment->parent_id : (int) $repliedComment->id;
        }

        $comment = $postcard->comments()->create([
            'user_id' => $user->id,
            'parent_id' => $parentId,
            'comment' => $validated['comment'],
        ]);
        $comment->load(['user', 'likes']);

        $actorName = trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->username ?: 'Someone');
        $preview = [
            'postcard_id' => (int) $postcard->id,
            'caption' => $postcard->caption,
            'comment' => $validated['comment'],
            'image' => $postcard->first_media_url ?: null,
        ];

        if ((int) $postcard->user_id !== (int) $user->id && $postcard->user) {
            Notification::record(
                'postcard_comment',
                $postcard->user,
                'New comment',
                $actorName.' commented on your postcard: '.$validated['comment'],
                $postcard,
                $user,
                $preview
            );
        }

        if ($repliedComment && $repliedComment->user
            && (int) $repliedComment->user_id !== (int) $user->id
            && (int) $repliedComment->user_id !== (int) $postcard->user_id) {
            Notification::record(
                'postcard_reply',
                $repliedComment->user,
                'New reply',
                $actorName.' replied to your comment: '.$validated['comment'],
                $postcard,
                $user,
                $preview
            );
        }

        return $this->ok('Comment added.', [
            'comment' => PostcardResource::comment($comment, $user),
        ], 201);
    }

    /**
     * POST /api/v1/postcard-comments/{comment}/like
     */
    public function likeComment(Request $request, PostcardComment $comment): JsonResponse
    {
        $user = $request->user();
        $postcard = $comment->postcard;

        if (! $postcard || $postcard->trashed() || $postcard->isExpired()) {
            return $this->notFound('Comment not found.');
        }

        $this->abortUnless($this->postcards->canView($postcard, $user), 'You are not authorized to view this postcard.');

        $like = $comment->likes()->where('user_id', $user->id)->first();

        if ($like) {
            $like->delete();
            $status = 'unliked';
        } else {
            $comment->likes()->create(['user_id' => $user->id]);
            $status = 'liked';

            if ($comment->user && (int) $comment->user_id !== (int) $user->id) {
                $actorName = trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->username ?: 'Someone');
                Notification::record(
                    'postcard_comment_like',
                    $comment->user,
                    'Comment liked',
                    $actorName.' liked your comment.',
                    $postcard,
                    $user,
                    [
                        'postcard_id' => (int) $postcard->id,
                        'comment' => $comment->comment,
                        'image' => $postcard->first_media_url ?: null,
                    ]
                );
            }
        }

        return $this->ok('Comment like toggled.', [
            'status' => $status,
            'likes_count' => (int) $comment->likes()->count(),
            'is_liked' => $status === 'liked',
        ]);
    }

    /**
     * DELETE /api/v1/postcard-comments/{comment}
     */
    public function deleteComment(Request $request, PostcardComment $comment): JsonResponse
    {
        $user = $request->user();
        $postcard = $comment->postcard;

        $this->abortUnless(
            (int) $comment->user_id === (int) $user->id
            || ($postcard && (int) $postcard->user_id === (int) $user->id),
            'You may only delete your own comments.'
        );

        $comment->delete();

        return $this->noContent();
    }

    public function repost(Request $request, Postcard $postcard): JsonResponse
    {
        $user = $request->user();

        if ($postcard->trashed() || $postcard->isExpired()) {
            return $this->notFound('Postcard not found.');
        }

        $this->abortUnless($this->postcards->canView($postcard, $user), 'You are not authorized to view this postcard.');

        $repost = PostcardRepost::updateOrCreate(
            ['postcard_id' => $postcard->id, 'user_id' => $user->id],
            ['expires_at' => now()->addHours(PostcardRepost::LIFETIME_HOURS)]
        );

        if ($repost->wasRecentlyCreated && (int) $postcard->user_id !== (int) $user->id && $postcard->user) {
            $actorName = trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->username ?: 'Someone');
            Notification::record(
                'postcard_repost',
                $postcard->user,
                'Postcard reposted',
                $actorName.' reposted your postcard.',
                $postcard,
                $user,
                [
                    'postcard_id' => (int) $postcard->id,
                    'caption' => $postcard->caption,
                    'image' => $postcard->first_media_url ?: null,
                ]
            );
        }

        $extendedMinutes = $repost->wasRecentlyCreated ? $this->extendLifetime($postcard, 10) : 0;

        return $this->ok('Postcard reposted.', [
            'repost' => [
                'id' => $repost->id,
                'expires_at' => optional($repost->expires_at)->toIso8601String(),
            ],
            'reposts_count' => (int) $postcard->reposts()->active()->count(),
            'is_reposted' => true,
            'expires_at' => optional($postcard->expires_at)->toIso8601String(),
            'extended_minutes' => $extendedMinutes,
        ], 201);
    }

    public function unrepost(Request $request, Postcard $postcard): JsonResponse
    {
        PostcardRepost::where('postcard_id', $postcard->id)
            ->where('user_id', $request->user()->id)
            ->delete();

        return $this->ok('Repost removed.', [
            'reposts_count' => (int) $postcard->reposts()->active()->count(),
            'is_reposted' => false,
        ]);
    }

    public function view(Request $request, Postcard $postcard): JsonResponse
    {
        $user = $request->user();

        if ($postcard->trashed() || $postcard->isExpired()) {
            return response()->json([
                'success' => false,
                'message' => 'Postcard expired.',
                'errors' => [],
            ], 410);
        }

        if ((int) $postcard->user_id === (int) $user->id) {
            return $this->ok('Skipped self view', ['views_count' => (int) $postcard->views()->count()]);
        }

        PostcardView::updateOrCreate(
            ['postcard_id' => $postcard->id, 'user_id' => $user->id],
            ['viewed_at' => now()]
        );

        return $this->ok('View recorded', [
            'views_count' => (int) $postcard->views()->count(),
        ]);
    }

    public function viewers(Request $request, Postcard $postcard): JsonResponse
    {
        $user = $request->user();

        if ($postcard->trashed()) {
            return $this->notFound('Postcard not found.');
        }

        $this->abortUnless($this->postcards->canView($postcard, $user), 'You are not authorized to view this postcard.');

        $views = $postcard->views()
            ->with('user')
            ->orderByDesc('viewed_at')
            ->limit(150)
            ->get();

        $viewers = $views->filter(fn ($v) => $v->user !== null)->map(function ($v) {
            $u = $v->user;
            $fullName = trim(($u->first_name ?? '').' '.($u->last_name ?? '')) ?: ($u->username ?? 'Akavaako user');
            $avatar = $u->profile_photo_url ?? ($u->profile_pic ? asset('storage/'.ltrim($u->profile_pic, '/')) : null);

            return [
                'id' => (int) $u->id,
                'full_name' => $fullName,
                'username' => $u->username,
                'avatar' => $avatar,
                'viewed_at' => optional($v->viewed_at)->toIso8601String() ?? optional($v->created_at)->toIso8601String(),
            ];
        })->values()->all();

        return $this->ok('Viewers retrieved.', [
            'viewers' => $viewers,
            'views_count' => (int) $postcard->views()->count(),
        ]);
    }

    private function notFound(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [],
        ], 404);
    }
}
