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
            'kind' => $notification->kind,
            'actor' => UserResource::public($notification->actor),
            'data' => $notification->data ?? (object) [],
            'related_id' => $notification->related_id,
            // A short, client-safe pointer (Postcard, Event, DailyPlan, ...) — the PHP class
            // name stays server-side so the app never has to know about it.
            'subject' => $notification->related_type ? class_basename($notification->related_type) : null,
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