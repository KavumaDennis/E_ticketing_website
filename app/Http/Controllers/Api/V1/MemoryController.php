<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\MemoryResource;
use App\Http\Resources\PostcardResource;
use App\Models\Event;
use App\Models\Memory;
use App\Models\MemoryComment;
use App\Models\MemoryLike;
use App\Models\MemoryMedia;
use App\Models\MemoryView;
use App\Models\Notification;
use App\Models\Postcard;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Services\MemoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MemoryController extends ApiController
{
    public function __construct(private readonly MemoryService $memories)
    {
    }

    /**
     * @return array<int, string>
     */
    private function relations(): array
    {
        $rel = [
            'user',
            'media',
            'event',
            'postcards.media',
            'postcards.user',
            'postcards.hashtags',
            'postcards.event',
            'postcards.place',
        ];
        if (Memory::hasCollaboratorsTable()) {
            $rel[] = 'collaborators';
        }

        return $rel;
    }

    /**
     * @return array<int, string>
     */
    private function counts(): array
    {
        $counts = [];
        if (Memory::hasViewsTable()) {
            $counts[] = 'views';
        }
        if (Memory::hasLikesTable()) {
            $counts[] = 'likes';
        }
        if (Memory::hasCommentsTable()) {
            $counts[] = 'comments';
        }

        return $counts;
    }

    public function index(Request $request): JsonResponse
    {
        $viewer = $request->user();
        $relations = $this->relations();
        $counts = $this->counts();

        $query = $request->input('scope') === 'friends'
            ? Memory::with($relations)->visibleTo($viewer)->where('user_id', '!=', $viewer->id)->latest()
            : Memory::with($relations)
                ->where(function ($q) use ($viewer) {
                    $q->where('user_id', $viewer->id);
                    if (Memory::hasCollaboratorsTable()) {
                        $q->orWhereHas('collaborators', fn ($c) => $c->where('users.id', $viewer->id));
                    }
                })
                ->latest();

        if ($counts !== []) {
            $query->withCount($counts);
        }

        $memories = $query->paginate((int) ($request->integer('per_page', 15) ?: 15));

        return $this->paged($memories, 'Memories retrieved successfully.', [
            'memories' => MemoryResource::many($memories->items(), $viewer),
        ]);
    }

    public function show(Request $request, Memory $memory): JsonResponse
    {
        $viewer = $request->user();

        $this->abortUnless($this->memories->canView($memory, $viewer), 'You are not authorized to view this memory.');

        return $this->ok('Memory retrieved successfully.', [
            'memory' => MemoryResource::one($this->load($memory), $viewer),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateMemory($request, creating: true);

        try {
            $memory = $this->memories->create(
                $request->user(),
                $validated,
                $this->files($request),
                $validated['postcard_ids'] ?? [],
                $validated['collaborator_ids'] ?? []
            );
        } catch (\InvalidArgumentException $e) {
            return $this->invalid($e->getMessage(), 'intent');
        }

        return $this->ok('Memory created successfully.', [
            'memory' => MemoryResource::one($this->load($memory), $request->user()),
        ], 201);
    }

    public function update(Request $request, Memory $memory): JsonResponse
    {
        $this->abortUnless(
            (int) $memory->user_id === (int) $request->user()->id,
            'You do not own this memory.'
        );

        $validated = $this->validateMemory($request, creating: false);

        try {
            $memory = $this->memories->update($memory, $validated, $this->files($request));
        } catch (\InvalidArgumentException $e) {
            return $this->invalid($e->getMessage(), 'event_id');
        }

        return $this->ok('Memory updated successfully.', [
            'memory' => MemoryResource::one($this->load($memory), $request->user()),
        ]);
    }

    public function destroy(Request $request, Memory $memory): JsonResponse
    {
        $this->abortUnless(
            (int) $memory->user_id === (int) $request->user()->id,
            'You do not own this memory.'
        );

        $this->memories->delete($memory);

        return $this->noContent();
    }

    public function addMedia(Request $request, Memory $memory): JsonResponse
    {
        $this->abortUnless(
            $this->memories->canContribute($memory, $request->user()),
            'Only the owner or tagged Squad collaborators can add clips to this memory.'
        );

        $request->validate([
            'media' => 'required|array|max:'.Memory::MAX_MEDIA,
            'media.*' => 'required|file|mimes:jpg,jpeg,png,webp,mp4,mov,webm|max:51200',
        ]);

        $this->memories->addMedia($memory, $this->files($request));

        return $this->ok('Media added successfully.', [
            'memory' => MemoryResource::one($this->load($memory), $request->user()),
        ]);
    }

    public function removeMedia(Request $request, Memory $memory, MemoryMedia $media): JsonResponse
    {
        $this->abortUnless(
            (int) $memory->user_id === (int) $request->user()->id,
            'You do not own this memory.'
        );

        try {
            $this->memories->removeMedia($memory, $media);
        } catch (\InvalidArgumentException $e) {
            return $this->invalid($e->getMessage(), 'media');
        }

        return $this->ok('Media removed successfully.', [
            'memory' => MemoryResource::one($this->load($memory), $request->user()),
        ]);
    }

    public function addCollaborators(Request $request, Memory $memory): JsonResponse
    {
        $this->abortUnless(
            (int) $memory->user_id === (int) $request->user()->id,
            'Only the memory owner can tag Squad collaborators.'
        );

        $validated = $request->validate([
            'collaborator_ids' => 'required|array|min:1|max:'.Memory::MAX_COLLABORATORS,
            'collaborator_ids.*' => 'integer|exists:users,id',
        ]);

        $this->memories->syncCollaborators($memory, $validated['collaborator_ids'], $request->user(), replace: false);

        return $this->ok('Squad collaborators updated.', [
            'memory' => MemoryResource::one($this->load($memory), $request->user()),
        ]);
    }

    public function removeCollaborator(Request $request, Memory $memory, User $user): JsonResponse
    {
        $actor = $request->user();
        $canRemove = (int) $memory->user_id === (int) $actor->id || (int) $user->id === (int) $actor->id;
        $this->abortUnless($canRemove, 'Not authorized to remove this collaborator.');

        if (Memory::hasCollaboratorsTable()) {
            $memory->collaborators()->detach($user->id);
        }

        return $this->ok('Collaborator removed.', [
            'memory' => MemoryResource::one($this->load($memory), $actor),
        ]);
    }

    public function togglePin(Request $request, Memory $memory): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless((int) $memory->user_id === (int) $user->id, 'You do not own this memory.');

        if (! Memory::hasPinnedColumn()) {
            return $this->ok('Pin toggled.', [
                'is_pinned' => false,
                'memory' => MemoryResource::one($this->load($memory), $user),
            ]);
        }

        $nextPinned = ! (bool) $memory->is_pinned;
        if ($nextPinned) {
            $currentPinned = (int) $user->memories()->where('is_pinned', true)->count();
            if ($currentPinned >= Memory::MAX_PINNED) {
                return $this->invalid('You can pin up to '.Memory::MAX_PINNED.' Memories to your Profile Highlights.', 'is_pinned');
            }
        }

        $memory->is_pinned = $nextPinned;
        $memory->save();

        return $this->ok($nextPinned ? 'Pinned to Profile Highlights.' : 'Unpinned from Profile Highlights.', [
            'is_pinned' => $nextPinned,
            'memory' => MemoryResource::one($this->load($memory), $user),
        ]);
    }

    public function like(Request $request, Memory $memory): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless($this->memories->canView($memory, $user), 'You are not authorized to view this memory.');

        if (! Memory::hasLikesTable()) {
            return $this->ok('Memory like toggled.', [
                'status' => 'liked',
                'likes_count' => 1,
                'is_liked' => true,
            ]);
        }

        $existing = MemoryLike::where('memory_id', $memory->id)->where('user_id', $user->id)->first();
        if ($existing) {
            $existing->delete();
            $status = 'unliked';
        } else {
            MemoryLike::create(['memory_id' => $memory->id, 'user_id' => $user->id]);
            $status = 'liked';

            if ((int) $memory->user_id !== (int) $user->id && $memory->user) {
                $actorName = trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->username ?: 'Someone');
                Notification::record(
                    'memory_like',
                    $memory->user,
                    'New reaction on your Memory',
                    $actorName.' loved your Memory.',
                    $memory,
                    $user,
                    [
                        'memory_id' => (int) $memory->id,
                        'owner_id' => (int) $memory->user_id,
                        'title' => $memory->title,
                        'image' => $memory->first_media_url ?: null,
                    ]
                );
            }
        }

        return $this->ok('Memory like toggled.', [
            'status' => $status,
            'likes_count' => (int) $memory->likes()->count(),
            'is_liked' => $status === 'liked',
        ]);
    }

    public function comments(Request $request, Memory $memory): JsonResponse
    {
        $viewer = $request->user();
        $this->abortUnless($this->memories->canView($memory, $viewer), 'You are not authorized to view this memory.');

        if (! Memory::hasCommentsTable()) {
            return $this->ok('Comments retrieved.', ['comments' => []]);
        }

        $comments = $memory->rootComments()
            ->with(['user', 'replies.user'])
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        return $this->ok('Comments retrieved.', [
            'comments' => MemoryResource::commentTree($comments),
        ]);
    }

    public function comment(Request $request, Memory $memory): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless($this->memories->canView($memory, $user), 'You are not authorized to view this memory.');

        $validated = $request->validate([
            'comment' => 'required|string|max:500',
            'parent_id' => 'nullable|integer',
        ]);

        if (! Memory::hasCommentsTable()) {
            return $this->invalid('Comments table not migrated yet.', 'comment');
        }

        $parentId = $validated['parent_id'] ?? null;
        if ($parentId) {
            $parent = MemoryComment::where('memory_id', $memory->id)->find($parentId);
            if (! $parent) {
                return $this->invalid('Invalid parent comment.', 'parent_id');
            }
            $parentId = $parent->parent_id ? (int) $parent->parent_id : (int) $parent->id;
        }

        $created = MemoryComment::create([
            'memory_id' => $memory->id,
            'user_id' => $user->id,
            'parent_id' => $parentId,
            'comment' => $validated['comment'],
        ]);
        $created->load(['user', 'replies']);

        if ((int) $memory->user_id !== (int) $user->id && $memory->user) {
            $actorName = trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->username ?: 'Someone');
            Notification::record(
                'memory_comment',
                $memory->user,
                'New comment on your Memory',
                $actorName.' commented on your Memory: '.$validated['comment'],
                $memory,
                $user,
                [
                    'memory_id' => (int) $memory->id,
                    'owner_id' => (int) $memory->user_id,
                    'title' => $memory->title,
                    'comment' => $validated['comment'],
                    'image' => $memory->first_media_url ?: null,
                ]
            );
        }

        return $this->ok('Comment posted.', [
            'comment' => MemoryResource::formatComment($created),
            'comments_count' => (int) $memory->comments()->count(),
        ], 201);
    }

    public function deleteComment(Request $request, MemoryComment $comment): JsonResponse
    {
        $user = $request->user();
        $memory = $comment->memory;

        $this->abortUnless(
            (int) $comment->user_id === (int) $user->id
            || ($memory && (int) $memory->user_id === (int) $user->id),
            'You may only delete your own comments.'
        );

        $comment->delete();

        return $this->noContent();
    }

    public function linkPostcards(Request $request, Memory $memory): JsonResponse
    {
        $this->abortUnless(
            (int) $memory->user_id === (int) $request->user()->id,
            'You do not own this memory.'
        );

        $validated = $request->validate([
            'postcard_ids' => 'required|array|min:1|max:20',
            'postcard_ids.*' => 'integer|exists:postcards,id',
        ]);

        try {
            $this->memories->linkPostcards($memory, $validated['postcard_ids']);
        } catch (\InvalidArgumentException $e) {
            return $this->invalid($e->getMessage(), 'postcard_ids');
        }

        return $this->ok('Postcards linked successfully.', [
            'memory' => MemoryResource::one($this->load($memory), $request->user()),
        ]);
    }

    public function unlinkPostcard(Request $request, Memory $memory, Postcard $postcard): JsonResponse
    {
        $this->abortUnless(
            (int) $memory->user_id === (int) $request->user()->id,
            'You do not own this memory.'
        );

        try {
            $this->memories->unlinkPostcard($memory, $postcard);
        } catch (\InvalidArgumentException $e) {
            return $this->invalid($e->getMessage(), 'postcard');
        }

        return $this->ok('Postcard unlinked successfully.', [
            'memory' => MemoryResource::one($this->load($memory), $request->user()),
        ]);
    }

    public function profile(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user();
        $isSelf = $viewer && (int) $viewer->id === (int) $user->id;
        $blocked = $viewer && ! $isSelf && ($user->hasBlocked($viewer->id) || $viewer->hasBlocked($user->id));

        if ($blocked) {
            return $this->ok('Memories retrieved successfully.', [
                'recaps' => [],
                'memories' => [],
                'attended_events' => [],
                'recap_draft' => null,
                'throwbacks' => [],
            ]);
        }

        $recaps = $user->postcards()
            ->with(['user', 'media', 'hashtags', 'event', 'place'])
            ->where('is_recap', true)
            ->visibleTo($viewer)
            ->latest()
            ->limit(30)
            ->get();

        $memoriesQuery = Memory::with($this->relations())
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id);
                if (Memory::hasCollaboratorsTable()) {
                    $q->orWhereHas('collaborators', fn ($c) => $c->where('users.id', $user->id));
                }
            })
            ->visibleTo($viewer);

        $counts = $this->counts();
        if ($counts !== []) {
            $memoriesQuery->withCount($counts);
        }

        if (Memory::hasPinnedColumn()) {
            $memoriesQuery->orderByDesc('is_pinned');
        }

        $memories = $memoriesQuery->latest()->limit(30)->get();

        $canViewAttendance = $isSelf || \App\Services\AttendanceVisibilityService::canView($viewer, $user);

        $attendedEvents = collect();
        if ($canViewAttendance) {
            $purchases = TicketPurchase::where('user_id', $user->id)
                ->where('status', 'paid')
                ->where('quantity', '>', 0)
                ->with('event')
                ->latest('paid_at')
                ->limit(60)
                ->get();

            $attendedEvents = $purchases
                ->unique('event_id')
                ->take(30)
                ->map(function ($purchase) {
                    $ev = $purchase->event;
                    $rawImg = $ev?->event_image ?? $ev?->image;
                    $resolvedImg = $rawImg
                        ? (str_starts_with($rawImg, 'http://') || str_starts_with($rawImg, 'https://')
                            ? $rawImg
                            : asset('storage/'.ltrim($rawImg, '/')))
                        : null;

                    return [
                        'event_id' => (int) $purchase->event_id,
                        'event_name' => $ev?->event_name,
                        'ticket_tier' => strtoupper((string) ($purchase->ticket_type ?: 'REGULAR')),
                        'venue' => $ev?->venue ?: ($ev?->location ?: null),
                        'paid_at' => optional($purchase->paid_at)->toIso8601String(),
                        'image' => $resolvedImg,
                    ];
                })
                ->values();
        }

        $recapDraft = $isSelf ? $this->buildMorningAfterDraft($user, $memories, $attendedEvents) : null;
        $throwbacks = $isSelf ? $this->buildThrowbacks($memories, $viewer) : [];

        return $this->ok('Memories retrieved successfully.', [
            'recaps' => PostcardResource::many($recaps, $viewer),
            'memories' => MemoryResource::many($memories, $viewer),
            'attended_events' => $attendedEvents,
            'recap_draft' => $recapDraft,
            'throwbacks' => $throwbacks,
        ]);
    }

    /**
     * Auto-Generated Morning-After "Night Recap Draft":
     * Bundles the user's recent PostCards/Moments (last 36h) or an un-recapped attended event
     * into a 1-tap ready-to-save Memory draft.
     */
    private function buildMorningAfterDraft(User $user, $existingMemories, $attendedEvents): ?array
    {
        $alreadyLinkedPostcardIds = [];
        $alreadyRecappedEventIds = [];
        foreach ($existingMemories as $m) {
            if ($m->event_id) {
                $alreadyRecappedEventIds[(int) $m->event_id] = true;
            }
            foreach ($m->postcards as $pc) {
                $alreadyLinkedPostcardIds[(int) $pc->id] = true;
            }
        }

        // Recent PostCards from the last 36 hours (including recently expired ones via withTrashed)
        $recentPostcards = Postcard::withTrashed()
            ->with(['media', 'event', 'place'])
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->subHours(36))
            ->orderByDesc('created_at')
            ->limit(12)
            ->get()
            ->filter(fn ($pc) => ! isset($alreadyLinkedPostcardIds[(int) $pc->id]))
            ->values();

        if ($recentPostcards->count() >= 1) {
            $linkedEvent = $recentPostcards->first(fn ($pc) => $pc->event !== null)?->event;
            $linkedPlace = $recentPostcards->first(fn ($pc) => $pc->place !== null)?->place;
            $previews = [];
            foreach ($recentPostcards as $pc) {
                foreach ($pc->media as $pm) {
                    if (count($previews) >= 4) {
                        break 2;
                    }
                    $previews[] = [
                        'url' => asset('storage/'.ltrim($pm->path, '/')),
                        'type' => $pm->type,
                    ];
                }
            }

            $suggestedTitle = $linkedEvent?->event_name
                ? $linkedEvent->event_name.' Recap'
                : ($linkedPlace?->name ? 'Night at '.$linkedPlace->name : 'Last Night’s Vibe Recap');

            return [
                'title' => $suggestedTitle,
                'note' => $recentPostcards->first()?->caption,
                'suggested_intent' => 'postcard',
                'event_id' => $linkedEvent ? (int) $linkedEvent->id : null,
                'event_name' => $linkedEvent?->event_name,
                'venue' => $linkedEvent?->venue ?? $linkedPlace?->name,
                'memory_date' => now()->format('Y-m-d'),
                'postcard_ids' => $recentPostcards->take(6)->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'preview_media' => $previews,
                'clip_count' => $recentPostcards->count(),
            ];
        }

        // Fallback: recently attended event (within last 7 days) with no Memory yet
        foreach ($attendedEvents as $att) {
            $eid = (int) ($att['event_id'] ?? 0);
            if ($eid <= 0 || isset($alreadyRecappedEventIds[$eid])) {
                continue;
            }
            $paidAt = ! empty($att['paid_at']) ? \Illuminate\Support\Carbon::parse($att['paid_at']) : null;
            if ($paidAt && $paidAt->greaterThanOrEqualTo(now()->subDays(7))) {
                return [
                    'title' => ($att['event_name'] ?? 'Event').' Official Recap',
                    'note' => null,
                    'suggested_intent' => 'event_recap',
                    'event_id' => $eid,
                    'event_name' => $att['event_name'] ?? null,
                    'venue' => $att['venue'] ?? null,
                    'memory_date' => $paidAt->format('Y-m-d'),
                    'postcard_ids' => [],
                    'preview_media' => ! empty($att['image']) ? [['url' => $att['image'], 'type' => 'image']] : [],
                    'clip_count' => 1,
                ];
            }
        }

        return null;
    }

    /**
     * "Throwback Revival": resurfaces past Memories (1 week / 1 month / 3 months / 1 year ago,
     * or top past Event Memory) paired with the organizer's next upcoming event CTA.
     */
    private function buildThrowbacks($memories, ?User $viewer): array
    {
        $results = [];
        $now = now();

        foreach ($memories as $memory) {
            $refDate = $memory->memory_date ?? $memory->created_at;
            if (! $refDate) {
                continue;
            }
            $daysAgo = (int) $refDate->diffInDays($now);
            if ($daysAgo < 5) {
                continue;
            }

            $milestone = null;
            if ($daysAgo >= 355 && $daysAgo <= 375) {
                $milestone = '1 Year Ago Tonight';
            } elseif ($daysAgo >= 175 && $daysAgo <= 190) {
                $milestone = '6 Months Ago';
            } elseif ($daysAgo >= 85 && $daysAgo <= 96) {
                $milestone = '3 Months Ago';
            } elseif ($daysAgo >= 27 && $daysAgo <= 34) {
                $milestone = '1 Month Ago Tonight';
            } elseif ($daysAgo >= 6 && $daysAgo <= 9) {
                $milestone = '1 Week Ago';
            } elseif (count($results) === 0 && $daysAgo >= 14) {
                $milestone = $daysAgo.' Days Ago';
            }

            if (! $milestone) {
                continue;
            }

            $nextEventPayload = null;
            if ($memory->event && $memory->event->organizer_id) {
                $nextEv = Event::where('organizer_id', $memory->event->organizer_id)
                    ->where('id', '!=', $memory->event->id)
                    ->whereDate('event_date', '>=', $now->toDateString())
                    ->orderBy('event_date')
                    ->first();

                if ($nextEv) {
                    $rawImg = $nextEv->event_image ?? $nextEv->image;
                    $nextEventPayload = [
                        'id' => (int) $nextEv->id,
                        'event_name' => $nextEv->event_name,
                        'event_date' => optional($nextEv->event_date)->format('Y-m-d'),
                        'venue' => $nextEv->venue ?: $nextEv->location,
                        'image' => $rawImg
                            ? (str_starts_with($rawImg, 'http') ? $rawImg : asset('storage/'.ltrim($rawImg, '/')))
                            : null,
                    ];
                }
            }

            $results[] = [
                'milestone_label' => $milestone,
                'days_ago' => $daysAgo,
                'memory' => MemoryResource::one($memory, $viewer),
                'organizer_next_event' => $nextEventPayload,
            ];

            if (count($results) >= 3) {
                break;
            }
        }

        return $results;
    }

    public function view(Request $request, Memory $memory): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless($this->memories->canView($memory, $user), 'You are not authorized to view this memory.');

        if (! Memory::hasViewsTable()) {
            return $this->ok('View recorded', ['views_count' => 0]);
        }

        if ((int) $memory->user_id === (int) $user->id) {
            return $this->ok('Skipped self view', ['views_count' => (int) $memory->views()->count()]);
        }

        MemoryView::updateOrCreate(
            ['memory_id' => $memory->id, 'user_id' => $user->id],
            ['viewed_at' => now()]
        );

        return $this->ok('View recorded', [
            'views_count' => (int) $memory->views()->count(),
        ]);
    }

    public function viewers(Request $request, Memory $memory): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless($this->memories->canView($memory, $user), 'You are not authorized to view this memory.');

        if (! Memory::hasViewsTable()) {
            return $this->ok('Viewers retrieved.', [
                'viewers' => [],
                'views_count' => 0,
            ]);
        }

        $views = $memory->views()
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
            'views_count' => (int) $memory->views()->count(),
        ]);
    }

    private function validateMemory(Request $request, bool $creating): array
    {
        $presence = $creating ? 'nullable' : 'sometimes';

        return $request->validate([
            'intent' => $creating
                ? 'required|string|in:'.implode(',', Memory::INTENTS)
                : 'prohibited',
            'event_id' => $presence.'|nullable|integer|exists:events,id',
            'title' => $presence.'|nullable|string|max:'.Memory::MAX_TITLE_LENGTH,
            'note' => $presence.'|nullable|string|max:'.Memory::MAX_NOTE_LENGTH,
            'privacy' => $presence.'|nullable|in:'.implode(',', Memory::PRIVACY),
            'is_pinned' => $presence.'|nullable|boolean',
            'memory_date' => $presence.'|nullable|date',
            'postcard_ids' => $creating ? 'nullable|array|max:20' : 'prohibited',
            'postcard_ids.*' => 'integer|exists:postcards,id',
            'collaborator_ids' => 'nullable|array|max:'.Memory::MAX_COLLABORATORS,
            'collaborator_ids.*' => 'integer|exists:users,id',
            'media' => 'nullable|array|max:'.Memory::MAX_MEDIA,
            'media.*' => 'nullable|file|mimes:jpg,jpeg,png,webp,mp4,mov,webm|max:51200',
        ]);
    }

    private function load(Memory $memory): Memory
    {
        $fresh = $memory->fresh($this->relations());
        $counts = $this->counts();
        if ($fresh && $counts !== []) {
            $fresh->loadCount($counts);
        }

        return $fresh;
    }

    /**
     * @return \Illuminate\Http\UploadedFile[]
     */
    private function files(Request $request): array
    {
        $files = $request->file('media', []);

        return array_values(array_filter(is_array($files) ? $files : [$files]));
    }

    private function invalid(string $message, string $field): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [$field => [$message]],
        ], 422);
    }
}
