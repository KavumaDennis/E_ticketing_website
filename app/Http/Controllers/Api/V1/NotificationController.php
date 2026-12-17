<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\NotificationResource;
use App\Http\Resources\UserResource;
use App\Models\Conversation;
use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class NotificationController extends ApiController
{
    /**
     * GET /api/v1/notifications
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = $user->notifications()->with('actor')->latest();

        if ($request->input('filter') === 'unread') {
            $query->whereNull('read_at');
        }

        $category = $request->input('category');
        if (is_string($category) && $category !== '' && $category !== 'all') {
            $query->forCategory($category);
        }

        $paginator = $query->paginate((int) ($request->integer('per_page', 25) ?: 25));

        $unreadByCategory = [];
        foreach (Notification::CATEGORY_KINDS as $cat => $kinds) {
            $unreadByCategory[$cat] = (int) $user->notifications()
                ->whereNull('read_at')
                ->whereIn('kind', $kinds)
                ->count();
        }

        return $this->paged($paginator, 'Notifications retrieved successfully.', [
            'recipient' => UserResource::public($user),
            'notifications' => NotificationResource::many($paginator->items()),
            'unread_count' => (int) $user->unreadNotificationsCount(),
            'category_counts' => $unreadByCategory,
        ]);
    }

    /**
     * GET /api/v1/notifications/unread-count
     *
     * The tab badge polls this rather than re-reading the whole list.
     * Also returns unread direct message count and recipient identity so
     * header badges and user-scoped notification watchers stay in sync.
     */
    public function unreadCount(Request $request): JsonResponse
    {
        $user = $request->user();

        $unreadMessages = (int) Conversation::whereHas('participants', function ($q) use ($user) {
            $q->where('user_id', $user->id)->whereNull('deleted_at');
        })
            ->permanent()
            ->join('messages', 'messages.conversation_id', '=', 'conversations.id')
            ->whereNull('messages.deleted_at')
            ->where('messages.sender_id', '!=', $user->id)
            ->whereNotExists(function ($q) use ($user) {
                $q->selectRaw('1')
                    ->from('message_reads')
                    ->whereColumn('message_reads.message_id', 'messages.id')
                    ->where('message_reads.user_id', $user->id);
            })
            ->count();

        return $this->ok('Unread count retrieved.', [
            'user_id' => (int) $user->id,
            'unread_count' => (int) $user->unreadNotificationsCount(),
            'unread_messages_count' => $unreadMessages,
        ]);
    }

    /**
     * GET /api/v1/notifications/{notification}
     */
    public function show(Request $request, Notification $notification): JsonResponse
    {
        $this->abortUnless((int) $notification->user_id === (int) $request->user()->id, 'You may only view your own notifications.');

        $notification->load('actor');

        return $this->ok('Notification retrieved successfully.', [
            'notification' => NotificationResource::one($notification),
        ]);
    }

    /**
     * POST /api/v1/notifications/{notification}/read
     */
    public function markAsRead(Request $request, Notification $notification): JsonResponse
    {
        $this->abortUnless((int) $notification->user_id === (int) $request->user()->id, 'You may only update your own notifications.');

        if (! $notification->read_at) {
            $notification->update(['read_at' => now()]);
        }

        return $this->ok('Notification marked as read.', [
            'notification' => NotificationResource::one($notification->fresh()->load('actor')),
        ]);
    }

    /**
     * POST /api/v1/notifications/read-all
     */
    public function markAllAsRead(Request $request): JsonResponse
    {
        $request->user()->notifications()->whereNull('read_at')->update(['read_at' => now()]);

        return $this->ok('All notifications marked as read.', [
            'unread_count' => 0,
        ]);
    }

    /**
     * DELETE /api/v1/notifications/{notification}
     */
    public function destroy(Request $request, Notification $notification): JsonResponse
    {
        $this->abortUnless((int) $notification->user_id === (int) $request->user()->id, 'You may only dismiss your own notifications.');

        $notification->delete();

        return $this->ok('Notification removed.', [
            'unread_count' => (int) $request->user()->unreadNotificationsCount(),
        ]);
    }

    /**
     * POST /api/v1/notifications/device-token
     * Registers the signed-in user's Expo/FCM push token so alerts identify the user cleanly.
     */
    public function registerDeviceToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'platform' => ['nullable', 'string', 'max:32'],
        ]);

        $user = $request->user();
        $cacheKey = 'user_push_tokens:'.$user->id;
        $tokens = Cache::get($cacheKey, []);
        $tokens[$validated['token']] = [
            'platform' => $validated['platform'] ?? 'unknown',
            'updated_at' => now()->toIso8601String(),
        ];
        Cache::put($cacheKey, $tokens, now()->addDays(60));

        return $this->ok('Device notification token registered.', [
            'user_id' => (int) $user->id,
            'registered' => true,
        ]);
    }
}