<?php

namespace App\Http\Resources;

use App\Models\Organizer;

class OrganizerResource
{
    public static function summary(?Organizer $organizer): ?array
    {
        if (! $organizer) {
            return null;
        }

        return [
            'id' => $organizer->id,
            'business_name' => $organizer->business_name,
            'description' => $organizer->description,
            'image' => $organizer->organizer_image
                ? asset('storage/'.ltrim($organizer->organizer_image, '/'))
                : asset('default.png'),
            'is_verified' => (bool) $organizer->is_verified,
            'tier' => $organizer->tier,
            'events_count' => (int) $organizer->events()->count(),
            'followers_count' => (int) $organizer->followers()->count(),
        ];
    }

    public static function one(?Organizer $organizer, bool $includeContact = false): ?array
    {
        if (! $organizer) {
            return null;
        }

        $data = static::summary($organizer);
        $data['owner'] = UserResource::one($organizer->user);
        $data['social'] = [
            'website' => $organizer->business_website,
            'facebook' => $organizer->facebook_url,
            'instagram' => $organizer->instagram_url,
            'twitter' => $organizer->twitter_url,
            'linkedin' => $organizer->linkedin_url,
        ];

        if ($includeContact) {
            $data['contact_email'] = $organizer->contact_email;
            $data['contact_number'] = $organizer->contact_number;
            $data['business_email'] = $organizer->business_email;
        }

        return $data;
    }

    public static function many(iterable $organizers, bool $includeContact = false): array
    {
        return array_values(array_filter(array_map(
            fn ($organizer) => static::one($organizer, $includeContact),
            iterator_to_array($organizers)
        )));
    }
}