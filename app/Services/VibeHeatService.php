<?php

namespace App\Services;

use App\Events\VibeHeatUpdated;
use App\Models\Event;
use App\Models\Place;
use App\Models\Postcard;
use App\Models\PulseMoment;
use App\Models\PulseStream;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Models\VibeFlashDrop;
use App\Models\VibeHeatSnapshot;
use App\Models\VibePresencePing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Akavaako Worldwide Live Vibe Heat Map ("PULSE Map") scoring & geospatial engine.
 *
 * Computes real-time 0..100 activity scores anywhere in the world from live PULSE streams,
 * recent moments, postcards, verified door QR check-ins, last-hour ticket sales, and
 * opt-in anonymized crowd presence cells — never fabricating fake heat.
 */
class VibeHeatService
{
    /** Curated worldwide event city hubs for coordinate & city resolution. */
    public const GLOBAL_REGIONS = [
        'London' => ['lat' => 51.507351, 'lng' => -0.127758, 'country' => 'United Kingdom'],
        'New York' => ['lat' => 40.712776, 'lng' => -74.005974, 'country' => 'United States'],
        'Los Angeles' => ['lat' => 34.052235, 'lng' => -118.243683, 'country' => 'United States'],
        'Miami' => ['lat' => 25.761681, 'lng' => -80.191788, 'country' => 'United States'],
        'Atlanta' => ['lat' => 33.748997, 'lng' => -84.387985, 'country' => 'United States'],
        'Toronto' => ['lat' => 43.653225, 'lng' => -79.383186, 'country' => 'Canada'],
        'Paris' => ['lat' => 48.856613, 'lng' => 2.352222, 'country' => 'France'],
        'Berlin' => ['lat' => 52.520008, 'lng' => 13.404954, 'country' => 'Germany'],
        'Amsterdam' => ['lat' => 52.367573, 'lng' => 4.904139, 'country' => 'Netherlands'],
        'Dubai' => ['lat' => 25.204849, 'lng' => 55.270782, 'country' => 'United Arab Emirates'],
        'Lagos' => ['lat' => 6.524379, 'lng' => 3.379206, 'country' => 'Nigeria'],
        'Nairobi' => ['lat' => -1.292066, 'lng' => 36.821945, 'country' => 'Kenya'],
        'Johannesburg' => ['lat' => -26.204103, 'lng' => 28.047305, 'country' => 'South Africa'],
        'Cape Town' => ['lat' => -33.924870, 'lng' => 18.424055, 'country' => 'South Africa'],
        'Accra' => ['lat' => 5.603717, 'lng' => -0.186964, 'country' => 'Ghana'],
        'Kigali' => ['lat' => -1.944073, 'lng' => 30.061885, 'country' => 'Rwanda'],
        'Dar es Salaam' => ['lat' => -6.792354, 'lng' => 39.208328, 'country' => 'Tanzania'],
        'Kampala' => ['lat' => 0.347596, 'lng' => 32.582520, 'country' => 'Uganda'],
        'Entebbe' => ['lat' => 0.051184, 'lng' => 32.463708, 'country' => 'Uganda'],
        'Jinja' => ['lat' => 0.424444, 'lng' => 33.204167, 'country' => 'Uganda'],
        'Tokyo' => ['lat' => 35.676192, 'lng' => 139.650311, 'country' => 'Japan'],
        'Sydney' => ['lat' => -33.868820, 'lng' => 151.209290, 'country' => 'Australia'],
        'Singapore' => ['lat' => 1.352083, 'lng' => 103.819839, 'country' => 'Singapore'],
        'Sao Paulo' => ['lat' => -23.550520, 'lng' => -46.633308, 'country' => 'Brazil'],
        'Mexico City' => ['lat' => 19.432608, 'lng' => -99.133209, 'country' => 'Mexico'],
    ];

    /** Known worldwide districts & local venue keywords for fallback geocoding when GPS is omitted. */
    private const KNOWN_HUBS = [
        // Global districts & cities
        'shoreditch' => ['lat' => 51.5255, 'lng' => -0.0785, 'city' => 'London', 'country' => 'United Kingdom'],
        'soho' => ['lat' => 51.5137, 'lng' => -0.1337, 'city' => 'London', 'country' => 'United Kingdom'],
        'brixton' => ['lat' => 51.4613, 'lng' => -0.1156, 'city' => 'London', 'country' => 'United Kingdom'],
        'london' => ['lat' => 51.5074, 'lng' => -0.1278, 'city' => 'London', 'country' => 'United Kingdom'],
        'brooklyn' => ['lat' => 40.6782, 'lng' => -73.9442, 'city' => 'New York', 'country' => 'United States'],
        'manhattan' => ['lat' => 40.7831, 'lng' => -73.9712, 'city' => 'New York', 'country' => 'United States'],
        'new york' => ['lat' => 40.7128, 'lng' => -74.0060, 'city' => 'New York', 'country' => 'United States'],
        'los angeles' => ['lat' => 34.0522, 'lng' => -118.2437, 'city' => 'Los Angeles', 'country' => 'United States'],
        'miami' => ['lat' => 25.7617, 'lng' => -80.1918, 'city' => 'Miami', 'country' => 'United States'],
        'atlanta' => ['lat' => 33.7490, 'lng' => -84.3880, 'city' => 'Atlanta', 'country' => 'United States'],
        'toronto' => ['lat' => 43.6532, 'lng' => -79.3832, 'city' => 'Toronto', 'country' => 'Canada'],
        'paris' => ['lat' => 48.8566, 'lng' => 2.3522, 'city' => 'Paris', 'country' => 'France'],
        'berlin' => ['lat' => 52.5200, 'lng' => 13.4050, 'city' => 'Berlin', 'country' => 'Germany'],
        'amsterdam' => ['lat' => 52.3676, 'lng' => 4.9041, 'city' => 'Amsterdam', 'country' => 'Netherlands'],
        'dubai' => ['lat' => 25.2048, 'lng' => 55.2708, 'city' => 'Dubai', 'country' => 'United Arab Emirates'],
        'tokyo' => ['lat' => 35.6762, 'lng' => 139.6503, 'city' => 'Tokyo', 'country' => 'Japan'],
        'sydney' => ['lat' => -33.8688, 'lng' => 151.2093, 'city' => 'Sydney', 'country' => 'Australia'],
        'singapore' => ['lat' => 1.3521, 'lng' => 103.8198, 'city' => 'Singapore', 'country' => 'Singapore'],
        'sao paulo' => ['lat' => -23.5505, 'lng' => -46.6333, 'city' => 'Sao Paulo', 'country' => 'Brazil'],
        'mexico city' => ['lat' => 19.4326, 'lng' => -99.1332, 'city' => 'Mexico City', 'country' => 'Mexico'],
        // Africa
        'lekki' => ['lat' => 6.4698, 'lng' => 3.5852, 'city' => 'Lagos', 'country' => 'Nigeria'],
        'victoria island' => ['lat' => 6.4281, 'lng' => 3.4219, 'city' => 'Lagos', 'country' => 'Nigeria'],
        'lagos' => ['lat' => 6.5244, 'lng' => 3.3792, 'city' => 'Lagos', 'country' => 'Nigeria'],
        'westlands' => ['lat' => -1.2673, 'lng' => 36.8110, 'city' => 'Nairobi', 'country' => 'Kenya'],
        'kilimani' => ['lat' => -1.2895, 'lng' => 36.7870, 'city' => 'Nairobi', 'country' => 'Kenya'],
        'nairobi' => ['lat' => -1.2921, 'lng' => 36.8219, 'city' => 'Nairobi', 'country' => 'Kenya'],
        'sandton' => ['lat' => -26.1076, 'lng' => 28.0567, 'city' => 'Johannesburg', 'country' => 'South Africa'],
        'johannesburg' => ['lat' => -26.2041, 'lng' => 28.0473, 'city' => 'Johannesburg', 'country' => 'South Africa'],
        'cape town' => ['lat' => -33.9249, 'lng' => 18.4241, 'city' => 'Cape Town', 'country' => 'South Africa'],
        'accra' => ['lat' => 5.6037, 'lng' => -0.1870, 'city' => 'Accra', 'country' => 'Ghana'],
        'kigali' => ['lat' => -1.9441, 'lng' => 30.0619, 'city' => 'Kigali', 'country' => 'Rwanda'],
        'dar es salaam' => ['lat' => -6.7924, 'lng' => 39.2083, 'city' => 'Dar es Salaam', 'country' => 'Tanzania'],
        // East Africa / Uganda local districts
        'kololo' => ['lat' => 0.3282, 'lng' => 32.5931, 'city' => 'Kampala', 'country' => 'Uganda'],
        'lugogo' => ['lat' => 0.3264, 'lng' => 32.6076, 'city' => 'Kampala', 'country' => 'Uganda'],
        'naguru' => ['lat' => 0.3435, 'lng' => 32.6069, 'city' => 'Kampala', 'country' => 'Uganda'],
        'bugolobi' => ['lat' => 0.3177, 'lng' => 32.6213, 'city' => 'Kampala', 'country' => 'Uganda'],
        'muyenga' => ['lat' => 0.2923, 'lng' => 32.6152, 'city' => 'Kampala', 'country' => 'Uganda'],
        'munyonyo' => ['lat' => 0.2377, 'lng' => 32.6203, 'city' => 'Kampala', 'country' => 'Uganda'],
        'ntinda' => ['lat' => 0.3544, 'lng' => 32.6126, 'city' => 'Kampala', 'country' => 'Uganda'],
        'bukoto' => ['lat' => 0.3515, 'lng' => 32.5973, 'city' => 'Kampala', 'country' => 'Uganda'],
        'acacia' => ['lat' => 0.3358, 'lng' => 32.5877, 'city' => 'Kampala', 'country' => 'Uganda'],
        'serena' => ['lat' => 0.3183, 'lng' => 32.5861, 'city' => 'Kampala', 'country' => 'Uganda'],
        'speke' => ['lat' => 0.2414, 'lng' => 32.6248, 'city' => 'Kampala', 'country' => 'Uganda'],
        'nakasero' => ['lat' => 0.3208, 'lng' => 32.5782, 'city' => 'Kampala', 'country' => 'Uganda'],
        'entebbe' => ['lat' => 0.0512, 'lng' => 32.4637, 'city' => 'Entebbe', 'country' => 'Uganda'],
        'jinja' => ['lat' => 0.4244, 'lng' => 33.2042, 'city' => 'Jinja', 'country' => 'Uganda'],
        'mbarara' => ['lat' => -0.6072, 'lng' => 30.6545, 'city' => 'Mbarara', 'country' => 'Uganda'],
        'gulu' => ['lat' => 2.7724, 'lng' => 32.2881, 'city' => 'Gulu', 'country' => 'Uganda'],
        'mbale' => ['lat' => 1.0784, 'lng' => 34.1810, 'city' => 'Mbale', 'country' => 'Uganda'],
        'fort portal' => ['lat' => 0.6546, 'lng' => 30.2801, 'city' => 'Fort Portal', 'country' => 'Uganda'],
        'kampala' => ['lat' => 0.3176, 'lng' => 32.5811, 'city' => 'Kampala', 'country' => 'Uganda'],
    ];

    /**
     * Resolve coordinates, city & country for an Event anywhere in the world.
     *
     * @return array{lat: float, lng: float, city: string, country: ?string, geohash: string}|null
     */
    public function resolveEventCoordinates(Event $event): ?array
    {
        if ($event->latitude !== null && $event->longitude !== null) {
            $lat = (float) $event->latitude;
            $lng = (float) $event->longitude;
            $inferred = $this->inferLocationMeta($lat, $lng, ($event->city ?? '').' '.($event->location ?? '').' '.($event->venue ?? ''));
            $city = $event->city ?: $inferred['city'];
            $country = $event->country ?: $inferred['country'];

            return [
                'lat' => $lat,
                'lng' => $lng,
                'city' => $city,
                'country' => $country,
                'geohash' => $event->geohash ?: $this->cellKey($lat, $lng),
            ];
        }

        $haystack = strtolower(trim(($event->city ?? '').' '.($event->location ?? '').' '.($event->venue ?? '').' '.($event->event_name ?? '')));
        $matched = null;
        foreach (self::KNOWN_HUBS as $needle => $coords) {
            if (str_contains($haystack, $needle)) {
                $matched = $coords;
                break;
            }
        }

        if (! $matched) {
            // Event has no coordinates and does not match any known hub; skip placing it on a fake city.
            return null;
        }

        // Deterministic micro-offset (~200-600m) by event ID so markers in the same area remain distinct.
        $angle = (($event->id * 137.5) % 360) * M_PI / 180;
        $radius = 0.002 + (($event->id % 5) * 0.0012);
        $lat = round($matched['lat'] + sin($angle) * $radius, 6);
        $lng = round($matched['lng'] + cos($angle) * $radius, 6);
        $city = $event->city ?: $matched['city'];
        $country = $event->country ?: ($matched['country'] ?? null);
        $geohash = $this->cellKey($lat, $lng);

        return compact('lat', 'lng', 'city', 'country', 'geohash');
    }

    /**
     * Build the full live heatmap payload for a bounding box, city/country, or radius around (lat, lng).
     */
    public function heatmap(array $filters = []): array
    {
        $userLat = isset($filters['lat']) && is_numeric($filters['lat']) ? (float) $filters['lat'] : null;
        $userLng = isset($filters['lng']) && is_numeric($filters['lng']) ? (float) $filters['lng'] : null;
        $radiusKm = isset($filters['radius_km']) && is_numeric($filters['radius_km']) ? max(1.0, min(20000.0, (float) $filters['radius_km'])) : null;
        $minLat = isset($filters['min_lat']) && is_numeric($filters['min_lat']) ? (float) $filters['min_lat'] : null;
        $maxLat = isset($filters['max_lat']) && is_numeric($filters['max_lat']) ? (float) $filters['max_lat'] : null;
        $minLng = isset($filters['min_lng']) && is_numeric($filters['min_lng']) ? (float) $filters['min_lng'] : null;
        $maxLng = isset($filters['max_lng']) && is_numeric($filters['max_lng']) ? (float) $filters['max_lng'] : null;
        $category = isset($filters['category']) && trim((string) $filters['category']) !== '' ? strtolower(trim((string) $filters['category'])) : null;
        $cityFilter = isset($filters['city']) && trim((string) $filters['city']) !== '' ? strtolower(trim((string) $filters['city'])) : null;
        $countryFilter = isset($filters['country']) && trim((string) $filters['country']) !== '' ? strtolower(trim((string) $filters['country'])) : null;
        $onlyLive = (bool) ($filters['only_live'] ?? false);

        $windowStart = now()->subMinutes(60);
        $defaultCurrency = strtoupper((string) config('app.currency', 'UGX'));

        // Fetch upcoming / currently live events worldwide (today's events + next 21 days).
        $events = Event::with(['organizer', 'media'])
            ->whereDate('event_date', '>=', now()->subDay()->toDateString())
            ->whereDate('event_date', '<=', now()->addDays(21)->toDateString())
            ->get();

        // Batch-load rolling 60m live signals in O(1) queries.
        $eventIds = $events->pluck('id')->all();

        $activeStreamsByEvent = PulseStream::whereIn('event_id', $eventIds)
            ->where('status', PulseStream::STATUS_ACTIVE)
            ->where('moderation_status', '!=', PulseStream::MODERATION_TERMINATED)
            ->select('event_id', DB::raw('COUNT(*) as stream_count'), DB::raw('SUM(viewer_count) as total_viewers'))
            ->groupBy('event_id')
            ->get()
            ->keyBy('event_id');

        // Anti-spam: count distinct contributors per 60m window for moments & postcards.
        $recentMomentsByEvent = PulseMoment::whereIn('event_id', $eventIds)
            ->where('created_at', '>=', $windowStart)
            ->where('moderation_status', 'approved')
            ->select('event_id', DB::raw('COUNT(DISTINCT user_id) as unique_uploaders'), DB::raw('COUNT(*) as total_moments'))
            ->groupBy('event_id')
            ->get()
            ->keyBy('event_id');

        $recentPostcardsByEvent = Postcard::whereIn('event_id', $eventIds)
            ->where('created_at', '>=', $windowStart)
            ->select('event_id', DB::raw('COUNT(DISTINCT user_id) as unique_posters'))
            ->groupBy('event_id')
            ->pluck('unique_posters', 'event_id');

        $recentCheckinsByEvent = TicketCheckIn::whereIn('event_id', $eventIds)
            ->where('created_at', '>=', $windowStart)
            ->select('event_id', DB::raw('COUNT(DISTINCT user_id) as checkins'))
            ->groupBy('event_id')
            ->pluck('checkins', 'event_id');

        $recentSalesByEvent = TicketPurchase::whereIn('event_id', $eventIds)
            ->where('status', 'paid')
            ->where('paid_at', '>=', $windowStart)
            ->select('event_id', DB::raw('SUM(quantity) as tickets_sold'))
            ->groupBy('event_id')
            ->pluck('tickets_sold', 'event_id');

        // Recent visual preview moments for bottom sheet (last 6 hours so users can see the real crowd).
        $recentMediaRows = PulseMoment::whereIn('event_id', $eventIds)
            ->where('moderation_status', 'approved')
            ->where('created_at', '>=', now()->subHours(6))
            ->latest('id')
            ->limit(80)
            ->get()
            ->groupBy('event_id');

        $activePings = VibePresencePing::where('expires_at', '>', now())->get();
        $activeFlashDropsByEvent = VibeFlashDrop::whereIn('event_id', $eventIds)
            ->where('status', VibeFlashDrop::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get()
            ->groupBy('event_id');
        $prevSnapshots = VibeHeatSnapshot::where('entity_type', 'event')
            ->whereIn('entity_id', $eventIds)
            ->get()
            ->keyBy('entity_id');

        $shouldSyncSnapshots = Cache::add('vibe:snapshots:synced', true, 45);
        $hotspots = [];
        $heatPoints = [];

        foreach ($events as $event) {
            if ($category && strtolower((string) $event->category) !== $category) {
                continue;
            }

            $coords = $this->resolveEventCoordinates($event);
            if (! $coords) {
                continue;
            }

            if ($cityFilter && strtolower($coords['city']) !== $cityFilter) {
                continue;
            }
            if ($countryFilter && strtolower((string) ($coords['country'] ?? '')) !== $countryFilter) {
                continue;
            }
            if ($minLat !== null && $coords['lat'] < $minLat) {
                continue;
            }
            if ($maxLat !== null && $coords['lat'] > $maxLat) {
                continue;
            }
            if ($minLng !== null && $coords['lng'] < $minLng) {
                continue;
            }
            if ($maxLng !== null && $coords['lng'] > $maxLng) {
                continue;
            }

            $distanceKm = ($userLat !== null && $userLng !== null)
                ? round($this->haversineKm($userLat, $userLng, $coords['lat'], $coords['lng']), 2)
                : null;

            if ($radiusKm !== null && $distanceKm !== null && $distanceKm > $radiusKm) {
                continue;
            }

            $streamRow = $activeStreamsByEvent->get($event->id);
            $activeStreams = (int) ($streamRow?->stream_count ?? 0);
            $streamViewers = (int) ($streamRow?->total_viewers ?? 0);

            $momentRow = $recentMomentsByEvent->get($event->id);
            $recentMoments = (int) ($momentRow?->unique_uploaders ?? 0) + (int) ($recentPostcardsByEvent[$event->id] ?? 0);
            $recentCheckins = (int) ($recentCheckinsByEvent[$event->id] ?? 0);
            $recentSales = (int) ($recentSalesByEvent[$event->id] ?? 0);

            // Count opt-in anonymized presence pings within 600m of venue.
            $presenceCount = 0;
            foreach ($activePings as $ping) {
                if ($this->haversineKm($coords['lat'], $coords['lng'], $ping->cell_lat, $ping->cell_lng) <= 0.6) {
                    $presenceCount++;
                }
            }

            // Compute weighted real-time vibe score (0..100).
            $streamPoints = min(30, ($activeStreams * 12) + (int) floor($streamViewers * 0.6));
            $momentPoints = min(25, $recentMoments * 5);
            $checkinPoints = min(25, $recentCheckins * 4);
            $salesPoints = min(10, $recentSales * 2);
            $presencePoints = min(10, $presenceCount * 2);
            $vibeScore = min(100, $streamPoints + $momentPoints + $checkinPoints + $salesPoints + $presencePoints);

            $startsAt = $event->startsAt();
            $endsAt = $event->matchingEndsAt();
            $isLiveNow = ($startsAt && $endsAt && now()->between($startsAt->copy()->subHour(), $endsAt))
                || $activeStreams > 0
                || $recentCheckins > 0;

            if ($onlyLive && ! $isLiveNow && $vibeScore < 15) {
                continue;
            }

            $tier = $this->tierForScore($vibeScore, $isLiveNow);
            $prev = $prevSnapshots->get($event->id);
            $velocity = $prev
                ? ($vibeScore >= $prev->vibe_score + 6 ? 'rising' : ($vibeScore <= $prev->vibe_score - 6 ? 'cooling' : 'steady'))
                : ($vibeScore >= 40 ? 'rising' : 'steady');

            // Persist snapshot for analytics & velocity tracking (throttled to once per 45s globally).
            if ($shouldSyncSnapshots) {
                VibeHeatSnapshot::updateOrCreate(
                    ['entity_type' => 'event', 'entity_id' => $event->id],
                    [
                        'latitude' => $coords['lat'],
                        'longitude' => $coords['lng'],
                        'city' => $coords['city'],
                        'country' => $coords['country'],
                        'geohash' => $coords['geohash'],
                        'vibe_score' => $vibeScore,
                        'tier' => $tier,
                        'trend_velocity' => $velocity,
                        'active_streams_count' => $activeStreams,
                        'recent_moments_count' => $recentMoments,
                        'recent_checkins_count' => $recentCheckins,
                        'recent_sales_count' => $recentSales,
                        'presence_count' => $presenceCount,
                        'computed_at' => now(),
                    ]
                );
            }

            $previewMedia = ($recentMediaRows->get($event->id) ?? collect())
                ->take(5)
                ->map(fn (PulseMoment $m) => [
                    'id' => (int) $m->id,
                    'media_type' => $m->media_type,
                    'url' => asset('storage/'.ltrim($m->thumbnail_path ?: $m->media_path, '/')),
                    'caption' => $m->caption,
                ])
                ->values()
                ->all();

            $hotspot = [
                'id' => 'event-'.$event->id,
                'entity_type' => 'event',
                'entity_id' => (int) $event->id,
                'name' => $event->event_name,
                'category' => $event->category ?: 'Event',
                'venue' => $event->venue ?: $event->location,
                'location' => $event->location,
                'city' => $coords['city'],
                'country' => $coords['country'],
                'latitude' => $coords['lat'],
                'longitude' => $coords['lng'],
                'image' => $event->first_media_url,
                'event_date' => optional($event->event_date)->toDateString(),
                'start_time' => $event->start_time,
                'regular_price' => (int) ($event->regular_price ?? 0),
                'currency' => $defaultCurrency,
                'is_sold_out' => (bool) $event->isSoldOut(),
                'is_live_now' => $isLiveNow,
                'vibe_score' => $vibeScore,
                'tier' => $tier,
                'tier_label' => $this->tierLabel($tier, $isLiveNow),
                'trend_velocity' => $velocity,
                'signals' => [
                    'active_streams' => $activeStreams,
                    'stream_viewers' => $streamViewers,
                    'recent_moments' => $recentMoments,
                    'recent_checkins' => $recentCheckins,
                    'recent_sales' => $recentSales,
                    'presence_count' => $presenceCount,
                ],
                'distance_km' => $distanceKm,
                'eta_minutes' => $distanceKm !== null ? max(3, (int) round(($distanceKm / 25) * 60)) : null,
                'recent_media' => $previewMedia,
                'flash_drops' => ($activeFlashDropsByEvent->get($event->id) ?? collect())
                    ->map(fn (VibeFlashDrop $d) => [
                        'id' => (int) $d->id,
                        'title' => $d->title,
                        'perk_type' => $d->perk_type,
                        'discount_percent' => (int) $d->discount_percent,
                        'remaining_claims' => max(0, (int) $d->max_claims - (int) $d->claims_count),
                        'radius_km' => (float) $d->radius_km,
                        'expires_at' => optional($d->expires_at)->toIso8601String(),
                    ])
                    ->values()
                    ->all(),
            ];

            $hotspots[] = $hotspot;

            if ($vibeScore > 0 || $isLiveNow) {
                $heatPoints[] = [
                    'latitude' => $coords['lat'],
                    'longitude' => $coords['lng'],
                    'weight' => round(max(0.18, $vibeScore / 100), 2),
                ];
            }
        }

        // Also include trending Places with coordinates anywhere in the world as secondary hotspots.
        if (! $onlyLive) {
            $places = Place::whereNotNull('latitude')->whereNotNull('longitude')->limit(60)->get();
            $placeIds = $places->pluck('id')->all();
            $recentPostcardsByPlace = empty($placeIds)
                ? collect()
                : Postcard::whereIn('place_id', $placeIds)
                    ->where('created_at', '>=', $windowStart)
                    ->select('place_id', DB::raw('COUNT(DISTINCT user_id) as unique_posters'))
                    ->groupBy('place_id')
                    ->pluck('unique_posters', 'place_id');

            foreach ($places as $place) {
                if ($category && strtolower((string) $place->category) !== $category) {
                    continue;
                }
                $lat = (float) $place->latitude;
                $lng = (float) $place->longitude;
                if ($minLat !== null && $lat < $minLat) {
                    continue;
                }
                if ($maxLat !== null && $lat > $maxLat) {
                    continue;
                }
                if ($minLng !== null && $lng < $minLng) {
                    continue;
                }
                if ($maxLng !== null && $lng > $maxLng) {
                    continue;
                }

                $meta = $this->inferLocationMeta($lat, $lng, ($place->area ?? '').' '.($place->address ?? ''));
                $city = $meta['city'];
                $country = $meta['country'];

                if ($cityFilter && strtolower($city) !== $cityFilter) {
                    continue;
                }
                if ($countryFilter && strtolower((string) ($country ?? '')) !== $countryFilter) {
                    continue;
                }
                $distanceKm = ($userLat !== null && $userLng !== null)
                    ? round($this->haversineKm($userLat, $userLng, $lat, $lng), 2)
                    : null;
                if ($radiusKm !== null && $distanceKm !== null && $distanceKm > $radiusKm) {
                    continue;
                }

                $recentPosts = (int) ($recentPostcardsByPlace[$place->id] ?? 0);

                $presenceCount = 0;
                foreach ($activePings as $ping) {
                    if ($this->haversineKm($lat, $lng, $ping->cell_lat, $ping->cell_lng) <= 0.5) {
                        $presenceCount++;
                    }
                }

                $score = min(100, ($recentPosts * 10) + ($presenceCount * 4) + ($place->trending ? 20 : 0));
                $tier = $this->tierForScore($score, $score >= 15);

                $hotspots[] = [
                    'id' => 'place-'.$place->id,
                    'entity_type' => 'place',
                    'entity_id' => (int) $place->id,
                    'name' => $place->name,
                    'category' => $place->category ?: 'Venue',
                    'venue' => $place->address ?: $place->area,
                    'location' => $place->area ?: $city,
                    'city' => $city,
                    'country' => $country,
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'image' => $place->photo_url ? asset('storage/'.ltrim($place->photo_url, '/')) : null,
                    'event_date' => null,
                    'start_time' => null,
                    'regular_price' => 0,
                    'currency' => $defaultCurrency,
                    'is_sold_out' => false,
                    'is_live_now' => $score >= 25,
                    'vibe_score' => $score,
                    'tier' => $tier,
                    'tier_label' => $this->tierLabel($tier, true),
                    'trend_velocity' => $score >= 40 ? 'rising' : 'steady',
                    'signals' => [
                        'active_streams' => 0,
                        'stream_viewers' => 0,
                        'recent_moments' => $recentPosts,
                        'recent_checkins' => 0,
                        'recent_sales' => 0,
                        'presence_count' => $presenceCount,
                    ],
                    'distance_km' => $distanceKm,
                    'eta_minutes' => $distanceKm !== null ? max(3, (int) round(($distanceKm / 25) * 60)) : null,
                    'recent_media' => [],
                ];

                if ($score >= 15) {
                    $heatPoints[] = [
                        'latitude' => $lat,
                        'longitude' => $lng,
                        'weight' => round(max(0.15, $score / 100), 2),
                    ];
                }
            }
        }

        // Add anonymized crowd presence cells (>= 3 pings in same cell) for spontaneous nightlife heat.
        $presenceCells = $activePings->groupBy('geohash_cell');
        foreach ($presenceCells as $pings) {
            if ($pings->count() >= 3) {
                $first = $pings->first();
                $heatPoints[] = [
                    'latitude' => (float) $first->cell_lat,
                    'longitude' => (float) $first->cell_lng,
                    'weight' => round(min(1.0, $pings->count() / 15), 2),
                ];
            }
        }

        // Sort hotspots: highest vibe_score first, then closest distance.
        usort($hotspots, function (array $a, array $b) {
            if ($b['vibe_score'] !== $a['vibe_score']) {
                return $b['vibe_score'] <=> $a['vibe_score'];
            }
            if ($a['distance_km'] !== null && $b['distance_km'] !== null) {
                return $a['distance_km'] <=> $b['distance_km'];
            }

            return 0;
        });

        // "Escape a Dull Spot" recommender when user coordinates are provided (works anywhere on Earth).
        $localVibeScore = null;
        $localAreaStatus = 'unknown';
        $escapeSuggestions = [];

        if ($userLat !== null && $userLng !== null) {
            $withinLocal = array_filter($hotspots, fn ($h) => $h['distance_km'] !== null && $h['distance_km'] <= 1.2);
            $localVibeScore = empty($withinLocal)
                ? 0
                : max(array_map(fn ($h) => (int) $h['vibe_score'], $withinLocal));

            $localAreaStatus = $localVibeScore >= 70
                ? 'on_fire'
                : ($localVibeScore >= 35 ? 'active' : 'quiet');

            if ($localVibeScore < 40) {
                $candidates = array_values(array_filter(
                    $hotspots,
                    fn ($h) => $h['distance_km'] !== null
                        && $h['distance_km'] > 0.4
                        && $h['distance_km'] <= 35.0
                        && ($h['vibe_score'] >= 35 || $h['is_live_now'])
                        && ! $h['is_sold_out']
                ));
                $escapeSuggestions = array_slice($candidates, 0, 3);
            }
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'local_status' => [
                'vibe_score' => $localVibeScore,
                'status' => $localAreaStatus,
                'is_dull' => $localAreaStatus === 'quiet',
            ],
            'escape_suggestions' => $escapeSuggestions,
            'heat_points' => $heatPoints,
            'hotspots' => $hotspots,
        ];
    }

    /**
     * Worldwide summary of active event cities, dynamically combining every city with live/upcoming
     * hotspots on Akavaako plus curated global hubs so users can explore any corner of the globe.
     */
    public function regionsSummary(): array
    {
        $map = Cache::remember('vibe:heatmap:base', 25, fn () => $this->heatmap());
        $hotspots = $map['hotspots'];

        // 1. Dynamically aggregate every city that actually has hotspots right now.
        $byCity = [];
        foreach ($hotspots as $h) {
            $cityName = trim((string) ($h['city'] ?? ''));
            if ($cityName === '' || strcasecmp($cityName, 'Global') === 0) {
                continue;
            }
            $key = strtolower($cityName);
            if (! isset($byCity[$key])) {
                $hub = self::GLOBAL_REGIONS[$cityName] ?? null;
                $byCity[$key] = [
                    'name' => $cityName,
                    'country' => $h['country'] ?? ($hub['country'] ?? null),
                    'lat_sum' => 0.0,
                    'lng_sum' => 0.0,
                    'count' => 0,
                    'peak' => 0,
                    'streams' => 0,
                ];
            }
            $byCity[$key]['lat_sum'] += (float) $h['latitude'];
            $byCity[$key]['lng_sum'] += (float) $h['longitude'];
            $byCity[$key]['count'] += 1;
            $byCity[$key]['peak'] = max($byCity[$key]['peak'], (int) $h['vibe_score']);
            $byCity[$key]['streams'] += (int) ($h['signals']['active_streams'] ?? 0);
        }

        $regions = [];
        foreach ($byCity as $agg) {
            $peak = $agg['peak'];
            $regions[] = [
                'name' => $agg['name'],
                'country' => $agg['country'],
                'latitude' => round($agg['lat_sum'] / max(1, $agg['count']), 6),
                'longitude' => round($agg['lng_sum'] / max(1, $agg['count']), 6),
                'hotspots_count' => $agg['count'],
                'peak_vibe_score' => $peak,
                'tier' => $this->tierForScore($peak, $peak >= 15),
                'active_streams' => $agg['streams'],
            ];
        }

        // 2. Append featured global hubs (up to 12 total quick-jump cities) so the world bar is always populated.
        $featuredOrder = ['London', 'New York', 'Lagos', 'Nairobi', 'Kampala', 'Dubai', 'Johannesburg', 'Paris', 'Toronto', 'Tokyo', 'Accra', 'Miami'];
        foreach ($featuredOrder as $hubName) {
            if (count($regions) >= 12) {
                break;
            }
            if (isset($byCity[strtolower($hubName)])) {
                continue;
            }
            $hub = self::GLOBAL_REGIONS[$hubName];
            $regions[] = [
                'name' => $hubName,
                'country' => $hub['country'],
                'latitude' => $hub['lat'],
                'longitude' => $hub['lng'],
                'hotspots_count' => 0,
                'peak_vibe_score' => 0,
                'tier' => 'upcoming',
                'active_streams' => 0,
            ];
        }

        usort($regions, function (array $a, array $b) {
            if ($b['peak_vibe_score'] !== $a['peak_vibe_score']) {
                return $b['peak_vibe_score'] <=> $a['peak_vibe_score'];
            }

            return $b['hotspots_count'] <=> $a['hotspots_count'];
        });

        return $regions;
    }

    /**
     * Record a privacy-preserving, coarse (~200m) presence ping anywhere in the world (30-min TTL).
     */
    public function recordPresencePing(User $user, float $lat, float $lng, ?string $explicitCity = null): VibePresencePing
    {
        $cellLat = round($lat / 0.002) * 0.002;
        $cellLng = round($lng / 0.002) * 0.002;
        $cellKey = $this->cellKey($cellLat, $cellLng);
        $meta = $this->inferLocationMeta($cellLat, $cellLng, (string) ($explicitCity ?? ''));
        $city = ($explicitCity && trim($explicitCity) !== '') ? trim($explicitCity) : $meta['city'];
        $sessionHash = hash('sha256', $user->id.':'.now()->toDateString().':akavaako-radar');

        $ping = VibePresencePing::updateOrCreate(
            ['session_hash' => $sessionHash],
            [
                'geohash_cell' => $cellKey,
                'cell_lat' => $cellLat,
                'cell_lng' => $cellLng,
                'city' => $city,
                'expires_at' => now()->addMinutes(30),
            ]
        );
        Cache::forget('vibe:heatmap:base');

        return $ping;
    }

    /**
     * Immediately remove the user's anonymized presence ping when they toggle Radar OFF.
     */
    public function clearPresencePing(User $user): void
    {
        $todayHash = hash('sha256', $user->id.':'.now()->toDateString().':akavaako-radar');
        $yesterdayHash = hash('sha256', $user->id.':'.now()->subDay()->toDateString().':akavaako-radar');
        VibePresencePing::whereIn('session_hash', [$todayHash, $yesterdayHash])->delete();
        Cache::forget('vibe:heatmap:base');
    }

    public function broadcastHotspotUpdate(array $hotspot): void
    {
        try {
            broadcast(new VibeHeatUpdated($hotspot));
        } catch (\Throwable $e) {
            Log::debug('VibeHeatUpdated broadcast skipped', ['error' => $e->getMessage()]);
        }
    }

    public function tierForScore(int $score, bool $isLive): string
    {
        if ($score >= 75) {
            return VibeHeatSnapshot::TIER_ON_FIRE;
        }
        if ($score >= 40) {
            return VibeHeatSnapshot::TIER_HEATING_UP;
        }
        if ($score >= 15) {
            return VibeHeatSnapshot::TIER_CHILL;
        }

        return $isLive ? VibeHeatSnapshot::TIER_COLD : 'upcoming';
    }

    private function tierLabel(string $tier, bool $isLive): string
    {
        return match ($tier) {
            VibeHeatSnapshot::TIER_ON_FIRE => 'On Fire',
            VibeHeatSnapshot::TIER_HEATING_UP => 'Heating Up',
            VibeHeatSnapshot::TIER_CHILL => 'Warming Up',
            'upcoming' => 'Starting Soon',
            default => $isLive ? 'Quiet Right Now' : 'Starting Soon',
        };
    }

    private function cellKey(float $lat, float $lng): string
    {
        return sprintf('%.3f:%.3f', $lat, $lng);
    }

    /**
     * Infer city & country globally without forcing non-Ugandan coordinates into Kampala.
     *
     * @return array{city: string, country: ?string}
     */
    private function inferLocationMeta(float $lat, float $lng, string $text): array
    {
        $lower = strtolower($text);
        foreach (self::GLOBAL_REGIONS as $city => $coords) {
            if ($lower !== '' && str_contains($lower, strtolower($city))) {
                return ['city' => $city, 'country' => $coords['country']];
            }
        }

        // Match nearest known global hub only if within 150 km so remote cities are never mislabeled.
        $nearest = null;
        $bestDist = 150.0;
        foreach (self::GLOBAL_REGIONS as $city => $coords) {
            $d = $this->haversineKm($lat, $lng, $coords['lat'], $coords['lng']);
            if ($d <= $bestDist) {
                $bestDist = $d;
                $nearest = ['city' => $city, 'country' => $coords['country']];
            }
        }

        if ($nearest) {
            return $nearest;
        }

        // Extract clean city fragment from comma-separated location string (e.g. "Downtown, Austin, USA").
        $parts = array_values(array_filter(array_map('trim', explode(',', $text))));
        if (! empty($parts)) {
            $candidate = count($parts) >= 2 ? $parts[count($parts) - 2] : $parts[0];
            $country = count($parts) >= 2 ? $parts[count($parts) - 1] : null;
            if ($candidate !== '' && strlen($candidate) <= 60) {
                return ['city' => $candidate, 'country' => $country && strlen($country) <= 60 ? $country : null];
            }
        }

        return ['city' => 'Global', 'country' => null];
    }

    public function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earthRadius * (2 * atan2(sqrt($a), sqrt(1 - $a)));
    }
}
