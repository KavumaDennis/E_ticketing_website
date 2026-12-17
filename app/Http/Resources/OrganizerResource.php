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

        $eventsCount = $organizer->events_count !== null
            ? (int) $organizer->events_count
            : (int) $organizer->events()->count();
        $followersCount = $organizer->followers_count !== null
            ? (int) $organizer->followers_count
            : (int) $organizer->followers()->count();

        return [
            'id' => $organizer->id,
            'business_name' => $organizer->business_name,
            'description' => $organizer->description,
            'image' => $organizer->organizer_image
                ? asset('storage/'.ltrim($organizer->organizer_image, '/'))
                : asset('default.png'),
            'is_verified' => (bool) $organizer->is_verified,
            'tier' => $organizer->tier,
            'events_count' => $eventsCount,
            'followers_count' => $followersCount,
            // Viewer-specific; false for guests so the mobile follow button can
            // render its real state instead of defaulting to "Follow".
            'is_following' => (bool) (auth()->id() && $organizer->followers()->whereKey(auth()->id())->exists()),
        ];
    }

    /**
     * @param  bool  $includeContact  Public business contact & social links (safe for public profile).
     * @param  bool  $includePrivate  Private payout/banking details (ONLY for owner/finance studio views).
     */
    public static function one(?Organizer $organizer, bool $includeContact = false, bool $includePrivate = false): ?array
    {
        if (! $organizer) {
            return null;
        }

        $data = static::summary($organizer);
        $data['owner'] = UserResource::one($organizer->relationLoaded('user') ? $organizer->user : $organizer->user()->first());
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
            $data['ticket_instructions'] = $organizer->ticket_instructions;
        }

        if ($includePrivate) {
            $data['business_email'] = $organizer->business_email;
            $data['payout_frequency'] = $organizer->payout_frequency ?? 'weekly';
            $data['payout_mobile_money_number'] = $organizer->payout_mobile_money_number;
            $data['payout_bank_name'] = $organizer->payout_bank_name;
            $data['payout_account_number'] = $organizer->payout_account_number;
            $data['payout_account_name'] = $organizer->payout_account_name;
            $data['show_logo_in_ticket'] = (bool) $organizer->show_logo_in_ticket;
            $data['upgraded_via'] = $organizer->upgraded_via ?? 'manual';
            $data['auto_upgraded_at'] = optional($organizer->auto_upgraded_at)->toIso8601String();
        }

        return $data;
    }

    public static function many(iterable $organizers, bool $includeContact = false, bool $includePrivate = false): array
    {
        return array_values(array_filter(array_map(
            fn ($organizer) => static::one($organizer, $includeContact, $includePrivate),
            iterator_to_array($organizers)
        )));
    }
}
