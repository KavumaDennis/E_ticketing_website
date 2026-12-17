<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\TrendResource;
use App\Models\EventMediaKitAsset;
use App\Models\Notification;
use App\Models\Trend;
use App\Models\TrendComment;
use App\Models\TrendLike;
use App\Models\UserFollow;
use App\Services\FeedRankingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class TrendController extends ApiController
{
    /**
     * GET /api/v1/trends
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Trend::with(['user', 'event.media', 'media', 'hashtags'])
            ->withCount(['likes', 'shares', 'saves', 'comments']);

        if ($user) {
            $blockedIds = $this->blockedUserIds($user->id);
            if (! empty($blockedIds)) {
                $query->whereNotIn('user_id', $blockedIds);
            }
        }

        if ($request->filled('search')) {
            $needle = $request->string('search');
            $query->where('caption', 'like', "%{$needle}%");
        }

        if ($request->filled('event_id')) {
            $query->where('event_id', $request->integer('event_id'));
        }

        if ($request->filled('hashtag')) {
            $tag = mb_strtolower(ltrim(trim((string) $request->input('hashtag')), '#'));
            if ($tag !== '') {
                $query->whereHas('hashtags', fn ($q) => $q->where('tag', $tag));
            }
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->boolean('saved_only') && $user) {
            $query->whereHas('saves', fn ($q) => $q->where('user_id', $user->id));
        }

        $hasScopedFilter = $request->filled('search')
            || $request->filled('event_id')
            || $request->filled('hashtag')
            || $request->filled('user_id')
            || $request->boolean('saved_only');

        $feedMode = strtolower((string) $request->input('feed', $hasScopedFilter ? 'latest' : 'for_you'));
        if ($feedMode === 'following' && $user) {
            $followingIds = UserFollow::where('follower_id', $user->id)->pluck('following_id')->all();
            $query->whereIn('user_id', ! empty($followingIds) ? $followingIds : [0]);
        }

        if ($request->filled('location')) {
            $query->trendingNear($request->location);
        }

        if ($request->boolean('editors_pick')) {
            $query->editorsPick();
        }

        if ($request->boolean('sponsored')) {
            $query->sponsored();
        }

        $page = max(1, (int) $request->integer('page', 1));
        $perPage = (int) ($request->integer('per_page', 10) ?: 10);

        if (in_array($feedMode, ['for_you', 'following'], true)) {
            $candidates = $query
                ->orderByDesc('created_at')
                ->limit(200)
                ->get();
            $trends = app(FeedRankingService::class)->rankTrends(
                $candidates,
                $user,
                $page,
                $perPage,
                $feedMode
            );
        } else {
            $trends = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);
        }

        return $this->paged($trends, 'Trends retrieved successfully.', [
            'trends' => TrendResource::many($trends->items(), $user),
        ]);
    }

    /**
     * GET /api/v1/trends/{trend}
     */
    public function show(Request $request, Trend $trend): JsonResponse
    {
        $trend->load(['user', 'event', 'media', 'hashtags']);

        return $this->ok('Trend retrieved successfully.', [
            'trend' => TrendResource::one($trend, $request->user()),
        ]);
    }

    /**
     * POST /api/v1/trends
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'caption' => 'required|string|max:5000',
            'event_id' => 'nullable|integer|exists:events,id',
            'challenge_id' => 'nullable|integer|exists:event_hype_challenges,id',
            'location' => 'nullable|string|max:255',
            'interest_tags' => 'nullable|array|max:10',
            'interest_tags.*' => 'string|max:50',
            'media' => 'nullable|array|max:10',
            'media.*' => 'nullable|file|mimes:jpg,jpeg,png,webp,mp4,mov,avi,wmv,webm|max:51200',
            'media_kit_asset_ids' => 'nullable|array|max:10',
            'media_kit_asset_ids.*' => 'integer|exists:event_media_kit_assets,id',
            'image' => 'nullable|file|mimes:jpg,jpeg,png,webp,mp4,mov,avi,wmv,webm|max:51200',
        ]);

        $challengeId = isset($validated['challenge_id']) ? (int) $validated['challenge_id'] : null;
        $mediaKitIds = $validated['media_kit_asset_ids'] ?? [];
        $validated['user_id'] = $user->id;
        unset($validated['media'], $validated['image'], $validated['challenge_id'], $validated['media_kit_asset_ids']);

        if ($challengeId && empty($validated['event_id'])) {
            $challenge = \App\Models\EventHypeChallenge::find($challengeId);
            if ($challenge) {
                $validated['event_id'] = $challenge->event_id;
            }
        }

        $trend = Trend::create($validated);

        $this->attachMedia($trend, $request);
        $this->attachMediaKitAssets($trend, $mediaKitIds);
        $trend->syncHashtags();

        if ($challengeId) {
            $challenge = \App\Models\EventHypeChallenge::find($challengeId);
            if ($challenge && $challenge->status === \App\Models\EventHypeChallenge::STATUS_ACTIVE) {
                \App\Models\EventChallengeEntry::firstOrCreate(
                    ['challenge_id' => $challenge->id, 'trend_id' => $trend->id],
                    ['user_id' => $user->id]
                );
            }
        }

        return $this->ok('Trend created successfully.', [
            'trend' => TrendResource::one($trend->load(['user', 'media', 'hashtags']), $user),
        ], 201);
    }

    /**
     * PUT /api/v1/trends/{trend}
     */
    public function update(Request $request, Trend $trend): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless((int) $trend->user_id === (int) $user->id, 'You do not own this trend.');

        $validated = $request->validate([
            'caption' => 'sometimes|required|string|max:5000',
            'event_id' => 'sometimes|nullable|integer|exists:events,id',
            'location' => 'sometimes|nullable|string|max:255',
            'interest_tags' => 'sometimes|nullable|array|max:10',
            'interest_tags.*' => 'string|max:50',
            'media' => 'nullable|array|max:10',
            'media.*' => 'nullable|file|mimes:jpg,jpeg,png,webp,mp4,mov,avi,wmv,webm|max:51200',
        ]);

        unset($validated['media']);
        $trend->update($validated);

        // New media is appended to the existing gallery (never silently dropped).
        $this->attachMedia($trend, $request);
        $trend->syncHashtags();

        return $this->ok('Trend updated successfully.', [
            'trend' => TrendResource::one($trend->fresh(['user', 'media', 'event', 'hashtags']), $user),
        ]);
    }

    /**
     * Persist uploaded trend media. Accepts the canonical `media[]` array and
     * the legacy single `image` field.
     */
    private function attachMedia(Trend $trend, Request $request): void
    {
        $files = [];
        if ($request->hasFile('media')) {
            $raw = $request->file('media');
            $files = is_array($raw) ? $raw : [$raw];
        }
        if ($request->hasFile('image')) {
            $files[] = $request->file('image');
        }
        if ($files === []) {
            return;
        }

        $order = (int) $trend->media()->max('order');
        $firstPath = null;

        foreach ($files as $file) {
            if (! $file) {
                continue;
            }
            $path = $file->store('trends', 'public');
            $mime = (string) $file->getMimeType();
            $trend->media()->create([
                'path' => $path,
                'type' => str_contains($mime, 'video') ? 'video' : 'image',
                'order' => ++$order,
            ]);
            $firstPath ??= $path;
        }

        if ($firstPath && ! $trend->image) {
            $trend->update(['image' => $firstPath]);
        }
    }


    /**
     * Attach official Event Media Kit assets directly on the server without
     * requiring the mobile client to download & re-upload remote HTTP files.
     *
     * @param  int[]  $assetIds
     */
    private function attachMediaKitAssets(Trend $trend, array $assetIds): void
    {
        if (empty($assetIds)) {
            return;
        }

        $assets = EventMediaKitAsset::whereIn('id', $assetIds)->get();
        $order = (int) $trend->media()->max('order');
        $firstPath = null;

        foreach ($assets as $asset) {
            if (! $asset->file_path) {
                continue;
            }
            $isVid = $asset->asset_type === 'teaser_video'
                || str_starts_with((string) $asset->mime_type, 'video/');
            $trend->media()->create([
                'path' => $asset->file_path,
                'type' => $isVid ? 'video' : 'image',
                'order' => ++$order,
            ]);
            $firstPath ??= $asset->file_path;
        }

        if ($firstPath && ! $trend->image) {
            $trend->update(['image' => $firstPath]);
        }
    }

    /**
     * DELETE /api/v1/trends/{trend}
     */
    public function destroy(Request $request, Trend $trend): JsonResponse
    {
        $this->abortUnless((int) $trend->user_id === (int) $request->user()->id, 'You do not own this trend.');

        $previousHashtags = $trend->hashtags()->get();
        $trend->hashtags()->detach();

        foreach ($trend->media as $media) {
            Storage::disk('public')->delete($media->path);
            $media->delete();
        }
        $trend->delete();

        foreach ($previousHashtags as $hashtag) {
            $hashtag->refreshUsagesCount();
        }

        return $this->noContent();
    }

    /**
     * POST /api/v1/trends/{trend}/like
     */
    public function like(Request $request, Trend $trend): JsonResponse
    {
        $user = $request->user();
        $like = $trend->likes()->where('user_id', $user->id)->first();

        if ($like) {
            $like->delete();
            $status = 'unliked';
        } else {
            $trend->likes()->create(['user_id' => $user->id]);
            $status = 'liked';

            if ($trend->user && (int) $trend->user_id !== (int) $user->id) {
                Notification::record(
                    'trend_like',
                    $trend->user,
                    'New like',
                    ($user->full_name ?: 'Someone').' liked your trend.',
                    $trend,
                    $user,
                    $trend->activityPreview()
                );
            }
        }

        return $this->ok('Trend like toggled.', [
            'status' => $status,
            'likes_count' => (int) $trend->likes()->count(),
            'is_liked' => $status === 'liked',
        ]);
    }

    /**
     * POST /api/v1/trends/{trend}/save
     */
    public function save(Request $request, Trend $trend): JsonResponse
    {
        $user = $request->user();
        $save = $trend->saves()->where('user_id', $user->id)->first();

        if ($save) {
            $save->delete();
            $status = 'unsaved';
        } else {
            $trend->saves()->create(['user_id' => $user->id]);
            $status = 'saved';
        }

        return $this->ok('Trend save toggled.', [
            'status' => $status,
            'saves_count' => (int) $trend->savesCount(),
            'is_saved' => $status === 'saved',
        ]);
    }

    /**
     * POST /api/v1/trends/{trend}/share
     * Idempotent share recording — repeat shares never unshare or decrement count.
     */
    public function share(Request $request, Trend $trend): JsonResponse
    {
        $user = $request->user();
        $share = $trend->shares()->firstOrCreate(['user_id' => $user->id]);

        if ($share->wasRecentlyCreated && $trend->user && (int) $trend->user_id !== (int) $user->id) {
            Notification::record(
                'trend_share',
                $trend->user,
                'Trend shared',
                ($user->full_name ?: 'Someone').' shared your trend.',
                $trend,
                $user,
                $trend->activityPreview()
            );
        }

        return $this->ok('Trend shared.', [
            'status' => 'shared',
            'shares_count' => (int) $trend->sharesCount(),
        ]);
    }

    /**
     * POST /api/v1/trend-comments/{comment}/like
     */
    public function likeComment(Request $request, TrendComment $comment): JsonResponse
    {
        $user = $request->user();
        $like = $comment->likes()->where('user_id', $user->id)->first();

        if ($like) {
            $like->delete();
            $status = 'unliked';
        } else {
            $comment->likes()->create(['user_id' => $user->id]);
            $status = 'liked';

            if ($comment->user && (int) $comment->user_id !== (int) $user->id) {
                $trend = $comment->trend;
                Notification::record(
                    'trend_comment_like',
                    $comment->user,
                    'Comment liked',
                    ($user->full_name ?: 'Someone').' liked your comment.',
                    $trend ?: $comment,
                    $user,
                    ($trend ? $trend->activityPreview() : []) + ['comment' => $comment->comment]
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
     * GET /api/v1/trends/{trend}/comments
     */
    public function comments(Request $request, Trend $trend): JsonResponse
    {
        $viewer = $request->user();
        $blockedIds = $viewer ? $this->blockedUserIds($viewer->id) : [];

        $query = $trend->rootComments()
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
            'comments' => TrendResource::tree($comments->items(), $viewer),
        ]);
    }

    /**
     * POST /api/v1/trends/{trend}/comments
     */
    public function comment(Request $request, Trend $trend): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'comment' => 'required|string|max:500',
            'parent_id' => 'nullable|integer',
        ]);

        $parentId = $validated['parent_id'] ?? null;
        $repliedComment = null;
        if ($parentId) {
            $repliedComment = TrendComment::where('trend_id', $trend->id)->with('user')->find($parentId);
            if (! $repliedComment) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid parent comment.',
                    'errors' => [],
                ], 422);
            }
            $parentId = $repliedComment->parent_id ? (int) $repliedComment->parent_id : (int) $repliedComment->id;
        }

        $comment = $trend->comments()->create([
            'user_id' => $user->id,
            'parent_id' => $parentId,
            'comment' => $validated['comment'],
        ]);
        $comment->load(['user', 'likes']);

        $preview = $trend->activityPreview() + ['comment' => $validated['comment']];

        if ($trend->user && (int) $trend->user_id !== (int) $user->id) {
            Notification::record(
                'trend_comment',
                $trend->user,
                'New comment',
                ($user->full_name ?: 'Someone').' commented on your trend: '.$validated['comment'],
                $trend,
                $user,
                $preview
            );
        }

        // A reply is aimed at the person being replied to, not only at the trend author.
        if ($repliedComment && $repliedComment->user
            && (int) $repliedComment->user_id !== (int) $user->id
            && (int) $repliedComment->user_id !== (int) $trend->user_id) {
            Notification::record(
                'trend_comment',
                $repliedComment->user,
                'New reply',
                ($user->full_name ?: 'Someone').' replied to you: '.$validated['comment'],
                $trend,
                $user,
                $preview
            );
        }

        return $this->ok('Comment added.', [
            'comment' => TrendResource::comment($comment, $user),
        ], 201);
    }

    /**
     * DELETE /api/v1/trend-comments/{comment}
     */
    public function deleteComment(Request $request, TrendComment $comment): JsonResponse
    {
        $user = $request->user();
        $trend = $comment->trend;
        $this->abortUnless(
            (int) $comment->user_id === (int) $user->id
            || ($trend && (int) $trend->user_id === (int) $user->id),
            'You may only delete your own comments.'
        );

        $comment->delete();

        return $this->noContent();
    }

    /**
     * @return int[]
     */
    private function blockedUserIds(int $viewerId): array
    {
        $iBlocked = DB::table('user_blocks')->where('blocker_id', $viewerId)->pluck('blocked_id')->all();
        $blockedMe = DB::table('user_blocks')->where('blocked_id', $viewerId)->pluck('blocker_id')->all();

        return array_values(array_unique(array_map('intval', array_merge($iBlocked, $blockedMe))));
    }
}