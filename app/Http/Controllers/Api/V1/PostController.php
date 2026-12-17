<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\PostcardResource;
use App\Models\Postcard;
use App\Services\PostcardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Backwards-compatible /posts endpoints.
 *
 * Posts were merged into Postcards; these endpoints now read and write the
 * canonical postcards store and keep the original `posts`/`post` response keys
 * so already-deployed mobile builds keep working during the transition.
 */
class PostController extends ApiController
{
    public function __construct(private readonly PostcardService $postcards)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $viewer = $request->user();

        $query = Postcard::with(['user', 'media', 'hashtags', 'event', 'place'])
            ->ofKind(Postcard::KIND_POSTCARD)
            ->active()
            ->visibleTo($viewer);

        if ($request->filled('event_id')) {
            $query->where('event_id', (int) $request->input('event_id'));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->input('user_id'));
        }

        if ($request->boolean('recaps_only')) {
            $query->recaps();
        }

        $posts = $query->latest()->paginate(
            (int) ($request->integer('per_page', 15) ?: 15)
        );

        return $this->paged($posts, 'Posts retrieved successfully.', [
            'posts' => PostcardResource::many($posts->items(), $viewer),
        ]);
    }

    public function show(Request $request, Postcard $post): JsonResponse
    {
        $viewer = $request->user();

        if ($post->trashed() || $post->isExpired()) {
            return $this->notFound('Post not found.');
        }

        $this->abortUnless($this->postcards->canView($post, $viewer), 'You are not authorized to view this post.');

        $post->load(['user', 'media', 'hashtags', 'event', 'place']);

        return $this->ok('Post retrieved successfully.', [
            'post' => PostcardResource::one($post, $viewer),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'caption' => 'nullable|string|max:'.PostcardService::MAX_CAPTION_LENGTH,
            'event_id' => 'nullable|integer|exists:events,id',
            'place_id' => 'nullable|integer|exists:places,id',
            'privacy' => 'nullable|in:'.implode(',', Postcard::PRIVACY),
            'is_recap' => 'nullable|boolean',
            'location' => 'nullable|string|max:255',
            'media' => 'nullable|array|max:'.PostcardService::MAX_MEDIA,
            'media.*' => 'nullable|file|mimes:jpg,jpeg,png,webp,mp4,mov,webm|max:51200',
        ]);

        try {
            $post = $this->postcards->create(
                $request->user(),
                $validated + ['kind' => Postcard::KIND_POSTCARD],
                $this->files($request)
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => ['caption' => [$e->getMessage()]],
            ], 422);
        }

        $post->load(['user', 'media', 'hashtags', 'event', 'place']);

        return $this->ok('Post created successfully.', [
            'post' => PostcardResource::one($post, $request->user()),
        ], 201);
    }

    public function destroy(Request $request, Postcard $post): JsonResponse
    {
        $this->abortUnless(
            (int) $post->user_id === (int) $request->user()->id,
            'You do not own this post.'
        );

        $this->postcards->delete($post);

        return $this->noContent();
    }

    /**
     * @return \Illuminate\Http\UploadedFile[]
     */
    protected function files(Request $request): array
    {
        $files = $request->file('media', []);

        return array_values(array_filter(is_array($files) ? $files : [$files]));
    }

    protected function notFound(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [],
        ], 404);
    }
}
