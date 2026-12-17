<?php

namespace App\Http\Resources;

use App\Models\Experience;
use App\Models\User;

/**
 * Transforms an Experience into a safe, public JSON representation for the mobile app.
 */
class ExperienceResource
{
    public static function one(?Experience $exp, ?User $viewer = null): ?array
    {
        if (! $exp) {
            return null;
        }

        // Experience model stores a single media_path/media_type (not a separate media relationship)
        $mediaArray = [];
        if ($exp->media_path) {
            $mediaArray[] = [
                'id' => $exp->id,
                'url' => asset('storage/' . ltrim($exp->media_path, '/')),
                'type' => $exp->media_type ?? 'image',
                'order' => 0,
            ];
        }

        $viewed = false;
        if ($viewer) {
            $viewed = $exp->views()->where('user_id', $viewer->id)->exists();
        }

        return [
            'id' => $exp->id,
            'user' => UserResource::one($exp->relationLoaded('user') ? $exp->user : $exp->user()->first()),
            'caption' => $exp->caption,
            'media' => $mediaArray,
            'viewed' => (bool) $viewed,
            'created_at' => optional($exp->created_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $experiences, ?User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($exp) => static::one($exp, $viewer),
            iterator_to_array($experiences)
        )));
    }
}