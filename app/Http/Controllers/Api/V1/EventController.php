<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\EventCommentResource;
use App\Http\Resources\EventResource;
use App\Models\Event;
use App\Models\EventComment;
use App\Models\EventView;
use App\Models\Like;
use App\Models\Organizer;
use App\Models\SavedEvent;
use App\Models\TicketPurchase;
use App\Models\Waitlist;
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
        $query = Event::with(['organizer'])->withCount('likes', 'comments')->upcoming();

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('event_name', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%");
            });
        }

        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        if ($request->filled('date')) {
            $query->whereDate('event_date', $request->date);
        }

        $viewer = $request->user();
        $events = $query->orderBy('created_at', 'desc')->paginate(
            (int) $request->integer('per_page', 20) ?: 20
        );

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
            'rootComments.user',
            'rootComments.likes',
            'rootComments.replies.user',
            'rootComments.replies.likes',
        ]);

        EventView::create([
            'event_id' => $event->id,
            'ip_address' => $request->ip(),
        ]);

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
        $this->abortUnless($event->organizer->user_id === $user->id, 'You do not own this event.');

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
        $organizer = Organizer::where('user_id', $user->id)->first();

        if (! $organizer) {
            throw ValidationException::withMessages([
                'organizer' => 'You must have an organizer profile to create events.',
            ]);
        }

        $validated = $request->validate([
            'event_name' => 'required|string|max:255',
            'category' => 'required|string|max:255',
            'location' => 'required|string|max:255',
            'venue' => 'required|string|max:255',
            'event_date' => 'required|date',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'sometimes|nullable|date_format:H:i|after:start_time',
            'description' => 'nullable|string',
            'ticket_instructions' => 'nullable|string|max:1000',
            'media.*' => 'nullable|file|mimes:jpg,jpeg,png,mp4,mov,avi,wmv,webm|max:51200',
            'media' => 'nullable|array|max:5',
            'regular_price' => 'nullable|numeric|min:0',
            'regular_quantity' => 'nullable|integer|min:0',
            'vip_price' => 'nullable|numeric|min:0',
            'vip_quantity' => 'nullable|integer|min:0',
            'vvip_price' => 'nullable|numeric|min:0',
            'vvip_quantity' => 'nullable|integer|min:0',
        ]);

        $validated['organizer_id'] = $organizer->id;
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

        return $this->ok('Event created successfully.', [
            'event' => EventResource::one($event->load('organizer'), $user),
        ], 201);
    }
/**
     * PUT /api/v1/events/{event}
     */
    public function update(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless($event->organizer->user_id === $user->id, 'You do not own this event.');

        $validated = $request->validate([
            'event_name' => 'required|string|max:255',
            'category' => 'nullable|string|max:255',
            'location' => 'nullable|string|max:255',
            'venue' => 'nullable|string|max:255',
            'event_date' => 'nullable|date',
            'start_time' => 'nullable|date_format:H:i',
            'end_time' => 'nullable|date_format:H:i|after:start_time',
            'description' => 'nullable|string',
            'ticket_instructions' => 'nullable|string|max:1000',
            'media.*' => 'nullable|file|mimes:jpg,jpeg,png,mp4,mov,avi,wmv,webm|max:51200',
            'media' => 'nullable|array|max:5',
            'regular_price' => 'nullable|numeric|min:0',
            'regular_quantity' => 'nullable|integer|min:0',
            'vip_price' => 'nullable|numeric|min:0',
            'vip_quantity' => 'nullable|integer|min:0',
            'vvip_price' => 'nullable|numeric|min:0',
            'vvip_quantity' => 'nullable|integer|min:0',
        ]);

        unset($validated['media']);

        if ($request->hasFile('media')) {
            foreach ($event->media as $media) {
                Storage::disk('public')->delete($media->path);
                $media->delete();
            }

            foreach ($request->file('media') as $index => $file) {
                $path = $file->store('events', 'public');
                $mime = $file->getMimeType();
                $type = str_contains($mime, 'video') ? 'video' : 'image';
                $event->media()->create([
                    'path' => $path,
                    'type' => $type,
                    'order' => $index,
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

            if ($event->organizer->user_id !== $user->id) {
                \App\Models\Notification::create([
                    'user_id' => $event->organizer->user_id,
                    'title' => 'New Like!',
                    'message' => "{$user->first_name} liked your event: {$event->event_name}",
                    'type' => 'info',
                    'related_id' => $event->id,
                    'related_type' => Event::class,
                    'action_url' => route('event.show', $event),
                ]);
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
        }

        return $this->ok('Saved event toggled.', [
            'status' => $status,
            'is_saved' => $status === 'saved',
        ]);
    }

    /**
     * GET /api/v1/events/{event}/comments
     */
    public function comments(Request $request, Event $event): JsonResponse
    {
        $comments = $event->rootComments()
            ->with(['user', 'likes', 'replies.user', 'replies.likes'])
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($comments, 'Comments retrieved successfully.', [
            'comments' => EventCommentResource::tree($comments->items()),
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
        if ($parentId) {
            EventComment::where('event_id', $event->id)->whereNull('parent_id')->findOrFail($parentId);
        }

        $comment = $event->comments()->create([
            'user_id' => $user->id,
            'parent_id' => $parentId,
            'comment' => $validated['comment'],
        ]);
        $comment->load(['user', 'likes']);

        return $this->ok('Comment added.', [
            'comment' => EventCommentResource::one($comment),
        ], 201);
    }

    /**
     * DELETE /api/v1/event-comments/{comment}
     */
    public function deleteComment(Request $request, EventComment $comment): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless($comment->user_id === $user->id, 'You may only delete your own comments.');

        $comment->delete();

        return $this->noContent();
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
}