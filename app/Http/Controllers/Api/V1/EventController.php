<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\EventCommentResource;
use App\Http\Resources\EventResource;
use App\Models\Event;
use App\Models\EventComment;
use App\Models\EventView;
use App\Models\Like;
use App\Models\MatchAvailability;
use App\Models\Notification;
use App\Models\Organizer;
use App\Models\SavedEvent;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Models\UserFollow;
use App\Models\Waitlist;
use App\Services\AttendanceVisibilityService;
use App\Services\FeedRankingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class EventController extends ApiController
{
    /**
     * GET /api/v1/events
     */
    public function index(Request $request): JsonResponse
    {
        $query = Event::with(['organizer', 'media'])
            ->withCount(['likes', 'comments', 'shares', 'savedBy as saves_count'])
            ->upcoming();

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('event_name', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%")
                    ->orWhere('venue', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%");
            });
        }

        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        if ($request->filled('date')) {
            $query->whereDate('event_date', $request->date);
        }

        $viewer = $request->user();
        $page = max(1, (int) $request->integer('page', 1));
        $perPage = (int) ($request->integer('per_page', 20) ?: 20);
        $hasExplicitFilter = $request->filled('search') || $request->filled('date');
        $defaultSort = $hasExplicitFilter ? 'soonest' : 'for_you';
        $sort = strtolower((string) $request->input('sort', $defaultSort));

        if (in_array($sort, ['for_you', 'trending'], true)) {
            $candidates = $query
                ->orderByDesc('created_at')
                ->limit(200)
                ->get();
            $events = app(FeedRankingService::class)->rankEvents(
                $candidates,
                $viewer,
                $page,
                $perPage,
                $sort
            );
        } elseif ($sort === 'soonest') {
            $events = $query->orderBy('event_date')->orderBy('start_time')->paginate($perPage);
        } else {
            $events = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);
        }

        return $this->paged($events, 'Events retrieved successfully.', [
            'events' => EventResource::many($events->items(), $viewer),
        ]);
    }

    /**
     * GET /api/v1/events/{event}
     */
    public function show(Request $request, Event $event): JsonResponse
    {
        $event->load([
            'organizer',
            'media',
            'rootComments.user',
            'rootComments.likes',
            'rootComments.replies.user',
            'rootComments.replies.likes',
        ]);

        // Dedupe views per IP within 15 minutes and allow internal callers (e.g. Checkout) to skip counting.
        if (! $request->boolean('skip_view')) {
            $ip = $request->ip();
            $recentView = EventView::where('event_id', $event->id)
                ->where('ip_address', $ip)
                ->where('created_at', '>=', now()->subMinutes(15))
                ->exists();
            if (! $recentView) {
                EventView::create([
                    'event_id' => $event->id,
                    'ip_address' => $ip,
                ]);
            }
        }

        return $this->ok('Event retrieved successfully.', [
            'event' => EventResource::one($event, $request->user()),
        ]);
    }

    /**
     * GET /api/v1/events/{event}/similar
     */
    public function similar(Request $request, Event $event): JsonResponse
    {
        $similar = Event::with('organizer')
            ->upcoming()
            ->where('category', $event->category)
            ->where('id', '!=', $event->id)
            ->take(5)
            ->get();

        return $this->ok('Similar events retrieved successfully.', [
            'events' => EventResource::many($similar, $request->user()),
        ]);
    }

    /**
     * GET /api/v1/event-categories
     */
    public function categories(Request $request): JsonResponse
    {
        $categories = Event::upcoming()->whereNotNull('category')
            ->select('category')->distinct()->orderBy('category')->pluck('category')->values();

        return $this->ok('Categories retrieved successfully.', [
            'categories' => $categories,
        ]);
    }

    /**
     * DELETE /api/v1/events/{event}
     */
    public function destroy(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless(
            (int) $this->ownerId($event) === (int) $user->id || \App\Support\EventStaff::canManage($event, $user),
            'You do not own this event.'
        );

        foreach ($event->media as $media) {
            Storage::disk('public')->delete($media->path);
            $media->delete();
        }

        if ($event->event_image) {
            Storage::disk('public')->delete($event->event_image);
        }

        $event->delete();

        return $this->noContent();
    }

    /**
     * POST /api/v1/events
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $organizer = Organizer::forManagingUser($user);

        $validated = $request->validate([
            'event_name' => 'required|string|max:255',
            'category' => 'required|string|max:255',
            'location' => 'required|string|max:255',
            'venue' => 'required|string|max:255',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'city' => 'nullable|string|max:80',
            'country' => 'nullable|string|max:80',
            'event_date' => 'required|date|after_or_equal:today',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'sometimes|nullable|date_format:H:i|after:start_time',
            'description' => 'nullable|string',
            'ticket_instructions' => 'nullable|string|max:1000',
            'media.*' => 'nullable|file|mimes:jpg,jpeg,png,webp,mp4,mov,avi,wmv,webm|max:51200',
            'media' => 'nullable|array|max:5',
            'regular_price' => 'nullable|numeric|min:0',
            'regular_quantity' => 'nullable|integer|min:0',
            'vip_price' => 'nullable|numeric|min:0',
            'vip_quantity' => 'nullable|integer|min:0',
            'vvip_price' => 'nullable|numeric|min:0',
            'vvip_quantity' => 'nullable|integer|min:0',
        ]);

        $validated['organizer_id'] = $organizer?->id;
        if (\Illuminate\Support\Facades\Schema::hasColumn('events', 'created_by_user_id')) {
            $validated['created_by_user_id'] = $user->id;
        }
        $validated['start_time'] = \Carbon\Carbon::createFromFormat('H:i', $request->start_time)->format('H:i:s');
        if ($request->filled('end_time')) {
            $validated['end_time'] = \Carbon\Carbon::createFromFormat('H:i', $request->end_time)->format('H:i:s');
        }

        unset($validated['media']);

        $event = Event::create($validated);

        if ($request->hasFile('media')) {
            foreach ($request->file('media') as $index => $file) {
                $path = $file->store('events', 'public');
                $mime = $file->getMimeType();
                $type = str_contains($mime, 'video') ? 'video' : 'image';
                $width = null;
                $height = null;
                $fullPath = storage_path('app/public/'.$path);

                if ($type === 'image') {
                    [$width, $height] = @getimagesize($fullPath);
                }

                $event->media()->create([
                    'path' => $path,
                    'type' => $type,
                    'order' => $index,
                    'width' => $width,
                    'height' => $height,
                ]);
            }
        }

        // Automatically promote normal users to full Organizer once they create > 10 events.
        $upgradeService = app(\App\Services\OrganizerUpgradeService::class);
        $autoUpgradedOrganizer = $upgradeService->evaluateAutoUpgrade($user);
        if ($autoUpgradedOrganizer) {
            $event->refresh();
        }
        $status = $upgradeService->statusFor($user->fresh());

        return $this->ok(
            $autoUpgradedOrganizer
                ? 'Event created! You have hosted more than '.(\App\Services\OrganizerUpgradeService::AUTO_UPGRADE_THRESHOLD).' events and been upgraded to an Organizer.'
                : 'Event created successfully.',
            [
                'event' => EventResource::one($event->load('organizer'), $user),
                'auto_upgraded_to_organizer' => $autoUpgradedOrganizer !== null,
                'organizer' => $autoUpgradedOrganizer ? \App\Http\Resources\OrganizerResource::one($autoUpgradedOrganizer, includeContact: true) : null,
                'organizer_status' => $status,
            ],
            201
        );
    }
/**
     * PUT /api/v1/events/{event}
     */
    public function update(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless(
            (int) $this->ownerId($event) === (int) $user->id || \App\Support\EventStaff::canManage($event, $user),
            'You do not own this event.'
        );

        // event_name/location/start_time are NOT NULL in the events table, so a
        // present-but-empty value must be a 422 rather than a QueryException.
        $validated = $request->validate([
            'event_name' => 'sometimes|required|string|max:255',
            'category' => 'nullable|string|max:255',
            'location' => 'sometimes|required|string|max:255',
            'venue' => 'nullable|string|max:255',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'city' => 'nullable|string|max:80',
            'country' => 'nullable|string|max:80',
            'event_date' => 'nullable|date',
            'start_time' => 'sometimes|required|date_format:H:i',
            'end_time' => 'nullable|date_format:H:i',
            'description' => 'nullable|string',
            'ticket_instructions' => 'nullable|string|max:1000',
            'media.*' => 'nullable|file|mimes:jpg,jpeg,png,webp,mp4,mov,avi,wmv,webm|max:51200',
            'media' => 'nullable|array|max:5',
            'regular_price' => 'nullable|numeric|min:0',
            'regular_quantity' => 'nullable|integer|min:0',
            'vip_price' => 'nullable|numeric|min:0',
            'vip_quantity' => 'nullable|integer|min:0',
            'vvip_price' => 'nullable|numeric|min:0',
            'vvip_quantity' => 'nullable|integer|min:0',
        ]);

        unset($validated['media']);

        // Editing only the end time still has to be checked against the start
        // time that will actually be stored — the new one, or the existing row's.
        if (! empty($validated['end_time'])) {
            $start = $validated['start_time'] ?? substr((string) $event->start_time, 0, 5);
            if ($start && $validated['end_time'] <= $start) {
                throw ValidationException::withMessages([
                    'end_time' => 'The end time must be after the start time.',
                ]);
            }
        }

        // The TIME columns hold H:i:s; store() normalises, so update() must too.
        foreach (['start_time', 'end_time'] as $timeField) {
            if (! empty($validated[$timeField])) {
                $validated[$timeField] = \Carbon\Carbon::createFromFormat('H:i', $validated[$timeField])->format('H:i:s');
            }
        }

        if ($request->hasFile('media')) {
            foreach ($event->media as $media) {
                Storage::disk('public')->delete($media->path);
                $media->delete();
            }

            foreach ($request->file('media') as $index => $file) {
                $path = $file->store('events', 'public');
                $mime = $file->getMimeType();
                $type = str_contains($mime, 'video') ? 'video' : 'image';
                $width = null;
                $height = null;
                if ($type === 'image') {
                    $dims = @getimagesize(storage_path('app/public/'.$path));
                    if (is_array($dims)) {
                        [$width, $height] = $dims;
                    }
                }
                $event->media()->create([
                    'path' => $path,
                    'type' => $type,
                    'order' => $index,
                    'width' => $width,
                    'height' => $height,
                ]);
            }
        }

        $event->update($validated);

        return $this->ok('Event updated successfully.', [
            'event' => EventResource::one($event->fresh()->load('organizer'), $user),
        ]);
    }
/**
     * POST /api/v1/events/{event}/like
     */
    public function like(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $like = Like::where('user_id', $user->id)->where('event_id', $event->id)->first();

        if ($like) {
            $like->delete();
            $status = 'unliked';
        } else {
            Like::create(['user_id' => $user->id, 'event_id' => $event->id]);
            $status = 'liked';

            if (($owner = $this->ownerUser($event, $user)) !== null) {
                Notification::record(
                    'event_like',
                    $owner,
                    'New like',
                    ($user->full_name ?: 'Someone').' liked your event: '.$event->event_name,
                    $event,
                    $user,
                    $event->activityPreview(),
                    'success'
                );
            }
        }

        return $this->ok('Like toggled.', [
            'status' => $status,
            'likes_count' => (int) $event->likes()->count(),
            'is_liked' => $status === 'liked',
        ]);
    }

    /**
     * POST /api/v1/events/{event}/save
     */
    public function save(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $saved = SavedEvent::where('user_id', $user->id)->where('event_id', $event->id)->first();

        if ($saved) {
            $saved->delete();
            $status = 'unsaved';
        } else {
            if (! $event->isUpcoming()) {
                return response()->json([
                    'success' => false,
                    'message' => 'This event has expired and cannot be saved.',
                    'errors' => [],
                ], 422);
            }
            SavedEvent::create(['user_id' => $user->id, 'event_id' => $event->id]);
            $status = 'saved';

            if (($owner = $this->ownerUser($event, $user)) !== null) {
                Notification::record(
                    'event_save',
                    $owner,
                    'Event saved',
                    ($user->full_name ?: 'Someone').' saved your event: '.$event->event_name,
                    $event,
                    $user,
                    $event->activityPreview()
                );
            }
        }

        return $this->ok('Saved event toggled.', [
            'status' => $status,
            'saves_count' => (int) $event->savedBy()->count(),
            'is_saved' => $status === 'saved',
        ]);
    }

    /**
     * POST /api/v1/events/{event}/share
     */
    public function share(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $shared = $event->shares()->where('users.id', $user->id)->exists();

        if ($shared) {
            $event->shares()->detach($user->id);
            $status = 'unshared';
        } else {
            $event->shares()->attach($user->id);
            $status = 'shared';

            if (($owner = $this->ownerUser($event, $user)) !== null) {
                Notification::record(
                    'event_share',
                    $owner,
                    'Event shared',
                    ($user->full_name ?: 'Someone').' shared your event: '.$event->event_name,
                    $event,
                    $user,
                    $event->activityPreview()
                );
            }
        }

        return $this->ok('Event share toggled.', [
            'status' => $status,
            'shares_count' => (int) $event->shares()->count(),
            'is_shared' => $status === 'shared',
        ]);
    }

    /**
     * GET /api/v1/events/{event}/comments
     */
    public function comments(Request $request, Event $event): JsonResponse
    {
        $viewer = $request->user();
        $blockedIds = $viewer ? $this->blockedUserIds((int) $viewer->id) : [];

        $query = $event->rootComments()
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
            'comments' => EventCommentResource::tree($comments->items(), $viewer),
        ]);
    }

    /**
     * POST /api/v1/events/{event}/comments
     */
    public function comment(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'comment' => 'required|string|max:500',
            'parent_id' => 'nullable|integer',
        ]);

        $parentId = $validated['parent_id'] ?? null;
        $repliedComment = null;
        if ($parentId) {
            $repliedComment = EventComment::where('event_id', $event->id)->with('user')->find($parentId);
            if (! $repliedComment) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid parent comment.',
                    'errors' => ['parent_id' => ['Invalid parent comment.']],
                ], 422);
            }
            $parentId = $repliedComment->parent_id ? (int) $repliedComment->parent_id : (int) $repliedComment->id;
        }

        $comment = $event->comments()->create([
            'user_id' => $user->id,
            'parent_id' => $parentId,
            'comment' => $validated['comment'],
        ]);
        $comment->load(['user', 'likes']);

        $preview = $event->activityPreview() + ['comment' => $validated['comment']];
        $name = $user->full_name ?: 'Someone';
        $owner = $this->ownerUser($event, $user);

        if ($owner !== null) {
            Notification::record(
                'event_comment',
                $owner,
                'New comment',
                $name.' commented on your event: '.$validated['comment'],
                $event,
                $user,
                $preview
            );
        }

        // A reply is aimed at the person being replied to — unless that is the owner
        // who was just told about the comment, or the commenter themselves.
        if ($repliedComment && $repliedComment->user
            && (int) $repliedComment->user_id !== (int) $user->id
            && (int) $repliedComment->user_id !== (int) optional($owner)->id) {
            Notification::record(
                'event_comment',
                $repliedComment->user,
                'New reply',
                $name.' replied to you: '.$validated['comment'],
                $event,
                $user,
                $preview
            );
        }

        return $this->ok('Comment added.', [
            'comment' => EventCommentResource::one($comment, $user),
        ], 201);
    }

    /**
     * DELETE /api/v1/event-comments/{comment}
     */
    public function deleteComment(Request $request, EventComment $comment): JsonResponse
    {
        $user = $request->user();
        $canModerate = $comment->event && \App\Support\EventStaff::canManage($comment->event, $user);
        $this->abortUnless(
            (int) $comment->user_id === (int) $user->id || $canModerate,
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
        $iBlocked = \Illuminate\Support\Facades\DB::table('user_blocks')->where('blocker_id', $viewerId)->pluck('blocked_id')->all();
        $blockedMe = \Illuminate\Support\Facades\DB::table('user_blocks')->where('blocked_id', $viewerId)->pluck('blocker_id')->all();

        return array_values(array_unique(array_map('intval', array_merge($iBlocked, $blockedMe))));
    }

    /**
     * POST /api/v1/event-comments/{comment}/like
     */
    public function likeComment(Request $request, EventComment $comment): JsonResponse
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
                $event = $comment->event;
                Notification::record(
                    'event_comment_like',
                    $comment->user,
                    'Comment liked',
                    ($user->full_name ?: 'Someone').' liked your comment.',
                    $event ?: $comment,
                    $user,
                    ($event ? $event->activityPreview() : []) + ['comment' => $comment->comment]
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
     * GET /api/v1/events/{event}/attendees
     *
     * Privacy-aware: aggregate counts for everyone; per-user rows only for
     * attendees who opted into Event Match for this event (plus the viewer).
     */
    public function attendees(Request $request, Event $event): JsonResponse
    {
        $viewer = $request->user();

        $paidCount = TicketPurchase::where('event_id', $event->id)
            ->where('status', 'paid')
            ->where('quantity', '>', 0)
            ->sum('quantity');

        $optedIn = \App\Models\MatchAvailability::where('event_id', $event->id)
            ->with('user')
            ->latest()
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        $blockedIds = $viewer
            ? array_unique(array_merge(
                $viewer->blockedUsers()->pluck('users.id')->all(),
                $viewer->blockedByUsers()->pluck('users.id')->all()
            ))
            : [];

        return $this->paged($optedIn, 'Attendees retrieved successfully.', [
            'total_tickets_sold' => (int) $paidCount,
            'opted_in_count' => (int) $optedIn->total(),
            'attendees' => collect($optedIn->items())
                ->reject(fn ($row) => in_array($row->user_id, $blockedIds, true))
                ->map(fn ($row) => [
                    'user' => \App\Http\Resources\UserResource::public($row->user),
                    'party_type' => $row->party_type,
                ])->values(),
        ]);
    }

    /**
     * GET /api/v1/events/{event}/friends-attending
     *
     * The "people you follow are attending" block on event detail. Three states are
     * kept apart on purpose: a door scan is verified attendance, a paid ticket is
     * only a ticket, and an Event Match opt-in is a plan. Privacy is applied per
     * person through AttendanceVisibilityService before any row leaves the server.
     */
    public function friendsAttending(Request $request, Event $event): JsonResponse
    {
        $viewer = $request->user();

        $validated = $request->validate([
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $perPage = (int) ($validated['per_page'] ?? 20);
        $page = (int) ($validated['page'] ?? 1);

        $followedIds = UserFollow::where('follower_id', $viewer->id)
            ->pluck('following_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($followedIds->isEmpty()) {
            return $this->emptyFriendsAttending($perPage, $page);
        }

        $verified = TicketCheckIn::where('event_id', $event->id)
            ->whereIn('user_id', $followedIds)
            ->selectRaw('user_id, MAX(checked_in_at) as checked_at')
            ->groupBy('user_id')
            ->pluck('checked_at', 'user_id');

        $ticketed = TicketPurchase::where('event_id', $event->id)
            ->where('status', 'paid')
            ->where('quantity', '>', 0)
            ->whereIn('user_id', $followedIds)
            ->selectRaw('user_id, MAX(paid_at) as paid_at, MAX(created_at) as purchased_at')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $planning = MatchAvailability::where('event_id', $event->id)
            ->whereIn('user_id', $followedIds)
            ->where('status', MatchAvailability::STATUS_AVAILABLE)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->pluck('created_at', 'user_id');

        // Weakest state first so the stronger signals overwrite it.
        $states = [];

        foreach ($planning as $userId => $at) {
            $states[(int) $userId] = ['status' => 'interested', 'at' => $at];
        }

        foreach ($ticketed as $userId => $row) {
            $states[(int) $userId] = [
                'status' => 'ticketed',
                'at' => $row->purchased_at ?? $row->paid_at,
            ];
        }

        foreach ($verified as $userId => $at) {
            $states[(int) $userId] = ['status' => 'verified', 'at' => $at];
        }

        $visibleIds = array_keys(AttendanceVisibilityService::visibleSubjectIds($viewer, array_keys($states)));
        $hiddenCount = count($states) - count($visibleIds);

        $users = User::whereIn('id', $visibleIds)->get()->keyBy('id');

        $mutualIds = UserFollow::where('following_id', $viewer->id)
            ->whereIn('follower_id', $visibleIds)
            ->pluck('follower_id')
            ->flip();

        $labels = [
            'verified' => 'Verified attendee',
            'ticketed' => 'Has a ticket',
            'interested' => 'Planning to go',
        ];

        $priority = ['verified' => 0, 'ticketed' => 1, 'interested' => 2];

        $rows = collect($visibleIds)
            ->map(function ($userId) use ($users, $states, $mutualIds, $labels) {
                $user = $users->get($userId);

                if ($user === null) {
                    return null;
                }

                $state = $states[(int) $userId];

                return [
                    'user' => \App\Http\Resources\UserResource::public($user),
                    'status' => $state['status'],
                    'status_label' => $labels[$state['status']],
                    'is_mutual' => $mutualIds->has((int) $userId),
                    'since' => $state['at'] ? \Illuminate\Support\Carbon::parse($state['at'])->toIso8601String() : null,
                ];
            })
            ->filter()
            ->values()
            ->sortBy(fn ($row) => mb_strtolower((string) ($row['user']['full_name'] ?? '')))
            ->sortBy(fn ($row) => $priority[$row['status']])
            ->values();

        $total = $rows->count();

        $paginator = new \Illuminate\Pagination\LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(),
            $total,
            $perPage,
            $page
        );

        return $this->paged($paginator, 'Friends attending retrieved successfully.', [
            'event_id' => (int) $event->id,
            'attendees' => $rows->forPage($page, $perPage)->values(),
            'summary' => [
                'count' => $total,
                'label' => $total === 0
                    ? 'None of the people you follow are attending yet.'
                    : ($total === 1
                        ? '1 person you follow is attending'
                        : $total.' people you follow are attending'),
                'hidden_by_privacy' => $hiddenCount,
            ],
        ]);
    }

    private function emptyFriendsAttending(int $perPage, int $page): JsonResponse
    {
        $paginator = new \Illuminate\Pagination\LengthAwarePaginator([], 0, $perPage, $page);

        return $this->paged($paginator, 'Friends attending retrieved successfully.', [
            'attendees' => [],
            'summary' => [
                'count' => 0,
                'label' => 'None of the people you follow are attending yet.',
                'hidden_by_privacy' => 0,
            ],
        ]);
    }

    /**
     * POST /api/v1/events/{event}/waitlist
     */
    public function waitlistJoin(Request $request, Event $event): JsonResponse
    {
        if (! $event->isSoldOut()) {
            return response()->json([
                'success' => false,
                'message' => 'Tickets are still available.',
                'errors' => [],
            ], 422);
        }

        Waitlist::firstOrCreate([
            'event_id' => $event->id,
            'user_id' => $request->user()->id,
        ]);

        return $this->ok("You've been added to the waitlist.");
    }

    /**
     * DELETE /api/v1/events/{event}/waitlist
     */
    public function waitlistLeave(Request $request, Event $event): JsonResponse
    {
        Waitlist::where('event_id', $event->id)
            ->where('user_id', $request->user()->id)
            ->delete();

        return $this->ok('You have left the waitlist.');
    }

    /**
     * events.organizer_id is a nullable FK with onDelete('set null'), so an
     * event can outlive its organizer. Reading ->user_id off null used to turn
     * ownership checks into a 500.
     */
    private function ownerId(Event $event): ?int
    {
        $organizerId = $event->getAttribute('organizer_id');

        if ($organizerId !== null) {
            $userId = $event->relationLoaded('organizer')
                ? optional($event->organizer)->user_id
                : Organizer::whereKey($organizerId)->value('user_id');

            if ($userId !== null) {
                return (int) $userId;
            }
        }

        $creatorId = $event->getAttribute('created_by_user_id');

        return $creatorId === null ? null : (int) $creatorId;
    }

    /** The person who should hear about activity on this event, if there is one. */
    private function ownerUser(Event $event, User $actor): ?User
    {
        $ownerId = $this->ownerId($event);

        if ($ownerId === null || $ownerId === (int) $actor->id) {
            return null;
        }

        return User::find($ownerId);
    }
}