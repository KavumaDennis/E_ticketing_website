<?php

namespace Database\Seeders;

use App\Models\Place;
use Illuminate\Database\Seeder;

/**
 * Seed places from the mobile prototype catalogue (development data only).
 * Never run against production — see task spec section 14.
 */
class PlaceSeeder extends Seeder
{
    public function run(): void
    {
        $places = [
            [
                'name' => 'Nakasero Market',
                'category' => 'Food & market',
                'area' => 'Kampala · Nakasero',
                'address' => 'Nakasero Hill, Kampala, Uganda',
                'latitude' => 0.3136,
                'longitude' => 32.5841,
                'photo_url' => 'https://picsum.photos/seed/akavaako-nakasero/640/420',
                'description' => 'A busy downtown market known for fresh food, fruit and street bites.',
                'trending' => true,
            ],
            [
                'name' => 'Gaba Beach',
                'category' => 'Outdoors',
                'area' => 'Kampala · Gaba',
                'address' => 'Lakeside Road, Gaba, Kampala, Uganda',
                'latitude' => 0.2772,
                'longitude' => 32.6497,
                'photo_url' => 'https://picsum.photos/seed/akavaako-gaba/640/420',
                'description' => 'Lakeside hangout with grills, music and weekend crowds by the water.',
                'trending' => true,
            ],
            [
                'name' => 'The Square Kampala',
                'category' => 'Nightlife',
                'area' => 'Kampala · Kololo',
                'address' => 'Kololo, Kampala, Uganda',
                'latitude' => 0.3210,
                'longitude' => 32.5890,
                'photo_url' => 'https://picsum.photos/seed/akavaako-square/640/420',
                'description' => 'Rooftop bar and event space popular for live sets and late nights.',
                'trending' => true,
            ],
            [
                'name' => 'Nomad Art Gallery',
                'category' => 'Arts & culture',
                'area' => 'Kampala · Bukoto',
                'address' => 'Bukoto Street, Kampala, Uganda',
                'latitude' => 0.3397,
                'longitude' => 32.5994,
                'photo_url' => 'https://picsum.photos/seed/akavaako-nomad/640/420',
                'description' => 'Independent gallery hosting exhibitions, workshops and small gigs.',
                'trending' => false,
            ],
            [
                'name' => 'Village Mall Bugolobi',
                'category' => 'Shopping',
                'area' => 'Kampala · Bugolobi',
                'address' => 'Bugolobi, Kampala, Uganda',
                'latitude' => 0.3110,
                'longitude' => 32.6070,
                'photo_url' => 'https://picsum.photos/seed/akavaako-village-mall/640/420',
                'description' => 'Neighbourhood mall with cafés, shops and a cinema.',
                'trending' => false,
            ],
        ];

        foreach ($places as $place) {
            Place::firstOrCreate(['name' => $place['name']], $place);
        }
    }
}
