<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\NotificationResource;
use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends ApiController
{
    /**
     * GET /api/v1/notifications
     */
    public function index(Request $request): JsonResponse
    {
        $paginator = $request->user()->notifications()
            ->latest()
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($paginator, 'Notifications retrieved successfully.', [
            'notifications' => NotificationResource::many($paginator->items()),
            'unread_count' => (int) $request->user()->unreadNotificationsCount(),
        ]);
    }

    /**
     * GET /api/v1/notifications/{notification}
     */
    public function show(Request $request, Notification $notification): JsonResponse
    {
        $this->abortUnless((int) $notification->user_id === (int) $request->user()->id, 'You may only view your own notifications.');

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
            'notification' => NotificationResource::one($notification->fresh()),
        ]);
    }

    /**
     * POST /api/v1/notifications/read-all
     */
    public function markAllAsRead(Request $request): JsonResponse
    {
        $request->user()->notifications()->whereNull('read_at')->update(['read_at' => now()]);

        return $this->ok('All notifications marked as read.');
    }
}