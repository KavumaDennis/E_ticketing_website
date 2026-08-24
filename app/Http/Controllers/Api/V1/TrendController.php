<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\TrendResource;
use App\Models\Trend;
use App\Models\TrendComment;
use App\Models\TrendLike;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class TrendController extends ApiController
{
    /**
     * GET /api/v1/trends
     */
    public function index(Request $request): JsonResponse
    {
        $query = Trend::with(['user', 'media'])->withCount('likes');

        if ($request->filled('location')) {
            $query->trendingNear($request->location);
        }

        if ($request->boolean('editors_pick')) {
            $query->editorsPick();
        }

        if ($request->boolean('sponsored')) {
            $query->sponsored();
        }

        $user = $request->user();
        $trends = $query->orderBy('is_editors_pick', 'desc')->latest()->paginate(
            (int) ($request->integer('per_page', 10) ?: 10)
        );

        return $this->paged($trends, 'Trends retrieved successfully.', [
            'trends' => TrendResource::many($trends->items(), $user),
        ]);
    }

    /**
     * GET /api/v1/trends/{trend}
     */
    public function show(Request $request, Trend $trend): JsonResponse
    {
        $trend->load(['user', 'event', 'media']);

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
            'title' => 'required|string|max:255',
            'body' => 'required|string',
            'event_id' => 'nullable|integer|exists:events,id',
            'location' => 'nullable|string|max:255',
            'interest_tags' => 'nullable|array',
            'interest_tags.*' => 'string|max:50',
            'image' => 'nullable|file|mimes:jpg,jpeg,png,mp4,mov,avi,wmv,webm|max:51200',
        ]);

        $validated['user_id'] = $user->id;
        unset($validated['image']);

        $trend = Trend::create($validated);

        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('trends', 'public');
            $mime = $request->file('image')->getMimeType();
            $type = str_contains($mime, 'video') ? 'video' : 'image';
            $trend->media()->create([
                'path' => $path,
                'type' => $type,
                'order' => 0,
            ]);
            $trend->update(['image' => $path]);
        }

        return $this->ok('Trend created successfully.', [
            'trend' => TrendResource::one($trend->load(['user', 'media']), $user),
        ], 201);
    }

    /**
     * DELETE /api/v1/trends/{trend}
     */
    public function destroy(Request $request, Trend $trend): JsonResponse
    {
        $this->abortUnless($trend->user_id === $request->user()->id, 'You do not own this trend.');

        foreach ($trend->media as $media) {
            Storage::disk('public')->delete($media->path);
            $media->delete();
        }
        $trend->delete();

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
        }

        return $this->ok('Trend like toggled.', [
            'status' => $status,
            'likes_count' => (int) $trend->likes()->count(),
            'is_liked' => $status === 'liked',
        ]);
    }

    /**
     * GET /api/v1/trends/{trend}/comments
     */
    public function comments(Request $request, Trend $trend): JsonResponse
    {
        $comments = $trend->rootComments()
            ->with(['user', 'likes', 'replies.user', 'replies.likes'])
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($comments, 'Comments retrieved successfully.', [
            'comments' => TrendResource::tree($comments->items(), $request->user()),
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
        if ($parentId) {
            $parent = TrendComment::where('trend_id', $trend->id)->whereNull('parent_id')->find($parentId);
            if (! $parent) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid parent comment.',
                    'errors' => [],
                ], 422);
            }
        }

        $comment = $trend->comments()->create([
            'user_id' => $user->id,
            'parent_id' => $parentId,
            'comment' => $validated['comment'],
        ]);
        $comment->load(['user', 'likes']);

        return $this->ok('Comment added.', [
            'comment' => TrendResource::comment($comment, $user),
        ], 201);
    }

    /**
     * DELETE /api/v1/trend-comments/{comment}
     */
    public function deleteComment(Request $request, TrendComment $comment): JsonResponse
    {
        $this->abortUnless($comment->user_id === $request->user()->id, 'You may only delete your own comments.');

        $comment->delete();

        return $this->noContent();
    }
}