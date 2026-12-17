<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\PostcardResource;
use App\Models\Postcard;
use App\Models\PostcardMedia;
use App\Services\FeedRankingService;
use App\Services\PostcardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PostcardController extends ApiController
{
    public function __construct(private readonly PostcardService $postcards)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $viewer = $request->user();

        $query = Postcard::with(['user', 'media', 'hashtags', 'event', 'place'])
            ->withCount(['likes', 'comments', 'reposts', 'views'])
            ->active()
            ->visibleTo($viewer);

        $requestedKind = strtolower((string) $request->input('kind', ''));
        if ($requestedKind !== '' && $requestedKind !== 'all') {
            $query->ofKind($requestedKind);
        } elseif ($requestedKind !== 'all' && ! $request->boolean('include_experiences')) {
            // Default to 45-min PostCards so 24h Moments (kind=experience) never leak into PostCard feeds.
            $query->ofKind('postcard');
        }

        if ($request->filled('event_id')) {
            $query->where('event_id', (int) $request->input('event_id'));
        }

        if ($request->filled('place_id')) {
            $query->where('place_id', (int) $request->input('place_id'));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->input('user_id'));
        }

        $hasScopedFilter = $request->filled('event_id')
            || $request->filled('place_id')
            || $request->filled('user_id');

        $feedMode = strtolower((string) $request->input('feed', $hasScopedFilter ? 'latest' : 'for_you'));
        if (($request->input('scope') === 'friends' || $feedMode === 'following') && $viewer) {
            $followingIds = \App\Models\UserFollow::where('follower_id', $viewer->id)
                ->pluck('following_id')
                ->all();
            $query->whereIn('user_id', ! empty($followingIds) ? $followingIds : [0]);
        }

        if ($request->boolean('recaps_only')) {
            $query->recaps();
        }

        $page = max(1, (int) $request->integer('page', 1));
        $perPage = (int) ($request->integer('per_page', 15) ?: 15);

        if (in_array($feedMode, ['for_you', 'following'], true)) {
            $candidates = $query->orderByDesc('created_at')->limit(160)->get();
            $postcards = app(FeedRankingService::class)->rankPostcards(
                $candidates,
                $viewer,
                $page,
                $perPage,
                $feedMode
            );
        } else {
            $postcards = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);
        }

        return $this->paged($postcards, 'Postcards retrieved successfully.', [
            'postcards' => PostcardResource::many($postcards->items(), $viewer),
        ]);
    }

    public function show(Request $request, Postcard $postcard): JsonResponse
    {
        $viewer = $request->user();

        if ($postcard->trashed() || $postcard->isExpired()) {
            return $this->notFound('Postcard not found.');
        }

        $this->abortUnless($this->postcards->canView($postcard, $viewer), 'You are not authorized to view this postcard.');

        $postcard->load(['user', 'media', 'hashtags', 'event', 'place']);

        return $this->ok('Postcard retrieved successfully.', [
            'postcard' => PostcardResource::one($postcard, $viewer),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validatePayload($request, creating: true);

        try {
            $postcard = $this->postcards->create(
                $request->user(),
                $validated,
                $this->files($request)
            );
        } catch (\InvalidArgumentException $e) {
            return $this->validationError($e->getMessage());
        }

        $postcard->load(['user', 'media', 'hashtags', 'event', 'place']);

        return $this->ok('Postcard created successfully.', [
            'postcard' => PostcardResource::one($postcard, $request->user()),
        ], 201);
    }

    public function update(Request $request, Postcard $postcard): JsonResponse
    {
        $this->abortUnless(
            (int) $postcard->user_id === (int) $request->user()->id,
            'You do not own this postcard.'
        );

        $validated = $this->validatePayload($request, creating: false);

        try {
            $postcard = $this->postcards->update($postcard, $validated, $this->files($request));
        } catch (\InvalidArgumentException $e) {
            return $this->validationError($e->getMessage());
        }

        return $this->ok('Postcard updated successfully.', [
            'postcard' => PostcardResource::one($postcard->fresh(['user', 'media', 'hashtags', 'event', 'place']), $request->user()),
        ]);
    }

    public function destroy(Request $request, Postcard $postcard): JsonResponse
    {
        $this->abortUnless(
            (int) $postcard->user_id === (int) $request->user()->id,
            'You do not own this postcard.'
        );

        $this->postcards->delete($postcard);

        return $this->noContent();
    }

    public function addMedia(Request $request, Postcard $postcard): JsonResponse
    {
        $this->abortUnless(
            (int) $postcard->user_id === (int) $request->user()->id,
            'You do not own this postcard.'
        );

        $request->validate([
            'media' => 'required|array|max:'.PostcardService::MAX_MEDIA,
            'media.*' => 'required|file|mimes:jpg,jpeg,png,webp,mp4,mov,webm|max:51200',
        ]);

        $this->postcards->addMedia($postcard, $this->files($request));

        return $this->ok('Media added successfully.', [
            'postcard' => PostcardResource::one($postcard->fresh(['user', 'media', 'hashtags', 'event', 'place']), $request->user()),
        ]);
    }

    public function removeMedia(Request $request, Postcard $postcard, PostcardMedia $media): JsonResponse
    {
        $this->abortUnless(
            (int) $postcard->user_id === (int) $request->user()->id,
            'You do not own this postcard.'
        );

        try {
            $this->postcards->removeMedia($postcard, $media);
        } catch (\InvalidArgumentException $e) {
            return $this->validationError($e->getMessage());
        }

        return $this->ok('Media removed successfully.', [
            'postcard' => PostcardResource::one($postcard->fresh(['user', 'media', 'hashtags', 'event', 'place']), $request->user()),
        ]);
    }

    private function validatePayload(Request $request, bool $creating): array
    {
        $presence = $creating ? 'nullable' : 'sometimes';

        return $request->validate([
            'caption' => $presence.'|nullable|string|max:'.PostcardService::MAX_CAPTION_LENGTH,
            'event_id' => $presence.'|nullable|integer|exists:events,id',
            'place_id' => $presence.'|nullable|integer|exists:places,id',
            'privacy' => $presence.'|nullable|in:'.implode(',', Postcard::PRIVACY),
            'is_recap' => $presence.'|nullable|boolean',
            'location' => $presence.'|nullable|string|max:255',
            'kind' => $creating ? 'nullable|in:postcard,experience' : 'prohibited',
            'media' => 'nullable|array|max:'.PostcardService::MAX_MEDIA,
            'media.*' => 'nullable|file|mimes:jpg,jpeg,png,webp,mp4,mov,webm|max:51200',
        ]);
    }

    /**
     * @return \Illuminate\Http\UploadedFile[]
     */
    private function files(Request $request): array
    {
        $files = $request->file('media', []);

        return array_values(array_filter(is_array($files) ? $files : [$files]));
    }

    private function notFound(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [],
        ], 404);
    }

    private function validationError(string $message, string $field = 'caption'): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [$field => [$message]],
        ], 422);
    }
}
