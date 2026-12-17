<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\Notification;
use App\Models\Postcard;
use App\Models\PostcardView;
use App\Models\User;
use App\Services\PostcardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Backwards-compatible /experiences endpoints.
 *
 * Experiences are now Postcards with `kind = experience` (24-hour lifetime).
 * These endpoints keep the `experiences`/`experience` response keys and payload
 * shape used by existing clients while reading and writing canonical rows.
 */
class ExperienceController extends ApiController
{
    public function __construct(private readonly PostcardService $postcards)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $viewer = $request->user();

        $query = Postcard::with(['user', 'media'])
            ->ofKind(Postcard::KIND_EXPERIENCE)
            ->active()
            ->visibleTo($viewer)
            ->latest();

        if ($viewer) {
            $followingIds = $viewer->following()->pluck('following_id');
            if ($followingIds->count() > 0) {
                $query->whereIn('user_id', $followingIds);
            }
        }

        $experiences = $query->paginate((int) ($request->integer('per_page', 30) ?: 30));

        return $this->paged($experiences, 'Experiences retrieved successfully.', [
            'experiences' => collect($experiences->items())
                ->map(fn (Postcard $postcard) => $this->payload($postcard, $viewer))
                ->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'media' => 'required|file|mimes:jpg,jpeg,png,webp,mp4,webm,mov|max:20480',
            'caption' => 'nullable|string|max:255',
        ]);

        $experience = $this->postcards->create(
            $request->user(),
            [
                'kind' => Postcard::KIND_EXPERIENCE,
                'caption' => $request->input('caption'),
                'privacy' => 'public',
            ],
            [$request->file('media')]
        );

        $experience->load(['user', 'media']);

        return $this->ok('Experience created successfully.', [
            'experience' => $this->payload($experience, $request->user()),
        ], 201);
    }

    public function view(Request $request, Postcard $experience): JsonResponse
    {
        $user = $request->user();

        if ($experience->isExpired()) {
            return $this->ok('Experience expired', [], 410);
        }

        if ((int) $experience->user_id === (int) $user->id) {
            return $this->ok('Skipped self view');
        }

        PostcardView::updateOrCreate(
            ['postcard_id' => $experience->id, 'user_id' => $user->id],
            ['viewed_at' => now()]
        );

        return $this->ok('View recorded');
    }

    public function react(Request $request, Postcard $experience): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'emoji' => 'required|string|max:10',
        ]);

        if ($experience->user && (int) $experience->user_id !== (int) $user->id) {
            $actorName = $user->full_name ?: ($user->username ?: 'Someone');
            Notification::record(
                'experience_reaction',
                $experience->user,
                'Moment reaction',
                $actorName.' reacted '.$validated['emoji'].' to your moment.',
                $experience,
                $user,
                [
                    'postcard_id' => (int) $experience->id,
                    'caption' => $experience->caption,
                    'image' => $experience->first_media_url ?: null,
                ]
            );
        }

        return $this->ok('Reaction recorded', [
            'emoji' => $validated['emoji'],
        ]);
    }

    private function payload(Postcard $postcard, ?User $viewer): array
    {
        $media = $postcard->relationLoaded('media') ? $postcard->media : $postcard->media()->get();

        return [
            'id' => $postcard->id,
            'user' => \App\Http\Resources\UserResource::one(
                $postcard->relationLoaded('user') ? $postcard->user : $postcard->user()->first()
            ),
            'caption' => $postcard->caption,
            'media' => $media->map(fn ($item) => [
                'id' => $item->id,
                'url' => asset('storage/'.ltrim($item->path, '/')),
                'type' => $item->type,
            ])->values(),
            'viewed' => (bool) ($viewer ? $postcard->isViewedBy($viewer) : false),
            'created_at' => optional($postcard->created_at)->toIso8601String(),
            'expires_at' => optional($postcard->expires_at)->toIso8601String(),
            'reactions' => [],
            'view_count' => (int) $postcard->views()->count(),
        ];
    }
}
