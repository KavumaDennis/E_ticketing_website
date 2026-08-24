<?php

namespace App\Http\Resources;

use App\Models\Notification;

class NotificationResource
{
    public static function one(Notification $notification): array
    {
        return [
            'id' => $notification->id,
            'title' => $notification->title,
            'message' => $notification->message,
            'type' => $notification->type,
            'related_id' => $notification->related_id,
            'related_type' => $notification->related_type,
            'action_url' => $notification->action_url,
            'read_at' => optional($notification->read_at)->toIso8601String(),
            'is_read' => (bool) $notification->read_at,
            'created_at' => optional($notification->created_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $notifications): array
    {
        return array_values(array_filter(array_map(
            fn ($notification) => static::one($notification),
            iterator_to_array($notifications)
        )));
    }
}