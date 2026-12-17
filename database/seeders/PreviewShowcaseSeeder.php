<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Rich, idempotent full-app preview seeder for Akavaako.
 *
 * Seeds cohesive East African / Kampala data across every feature in the mobile app:
 * - Events & Trends spanning 3 full months (past, live today, next 2+ months)
 * - Places, Postcards (Live 45-Min Posts + Recaps), 24h Moments & Experiences
 * - Memories, Daily Plans & Invitations, Event Wish Lists & Group Chip-In Pools
 * - Akavaako PULSE (live streams, moments, comments, reactions, crowd prompts)
 * - Vibe Map (heat snapshots, flash drops, 24h move polls, presence pings)
 * - Viral Marketing (campaigns, hype challenges, squad drops, media kits, promoter ledger)
 * - Tickets, Purchases, Check-ins, Event Passport Stamps, Achievements & Rewards
 * - Event Matching (availabilities, groups, matches), Conversations, Messages & Notifications
 */
class PreviewShowcaseSeeder extends Seeder
{
    public function run(): void
    {
        $assets = PreviewImageGenerator::ensureAssets();
        $now = Carbon::now();

        // Primary logged-in preview account (User #27 kavumadennis, fallback to first user)
        $me = DB::table('users')->where('id', 27)->first() ?? DB::table('users')->orderBy('id')->first();
        if (!$me) {
            $this->command?->error('No users found in database.');
            return;
        }
        $meId = (int) $me->id;

        // ------------------------------------------------------------------
        // 1. Polish friends & user profiles + mutual follows with User #27
        // ------------------------------------------------------------------
        $friendProfiles = [
            ['first' => 'Tendo', 'last' => 'Phillip', 'username' => 'tendophillip', 'bio' => 'Kampala DJ, Afro-house curator & rooftop regular.'],
            ['first' => 'Moses', 'last' => 'King', 'username' => 'mosesking', 'bio' => 'Live concerts, vinyl records, and Sunday brunches.'],
            ['first' => 'Esther', 'last' => 'Nakimera', 'username' => 'esthernakimera', 'bio' => 'Fashion stylist & Kampala nightlife tastemaker.'],
            ['first' => 'Daisy', 'last' => 'Nakazzi', 'username' => 'daisynakazzi', 'bio' => 'Chasing sunsets by Lake Victoria & good coffee.'],
            ['first' => 'Sasha', 'last' => 'Namukasa', 'username' => 'sashanamukasa', 'bio' => 'Art galleries, supper clubs & weekend road trips.'],
            ['first' => 'Brian', 'last' => 'Kato', 'username' => 'briankato', 'bio' => 'Event photographer capturing Kampala after dark.'],
            ['first' => 'Amina', 'last' => 'Nantongo', 'username' => 'aminanantongo', 'bio' => 'Foodie, nyama choma critic & Amapiano dancer.'],
            ['first' => 'Jordan', 'last' => 'Muwanga', 'username' => 'jordanmuwanga', 'bio' => 'Building cool things by day, front row by night.'],
            ['first' => 'Chloe', 'last' => 'Atim', 'username' => 'chloeakim', 'bio' => 'Wellness runs, acoustic sets & rooftop cocktails.'],
            ['first' => 'Liam', 'last' => 'Ssemakula', 'username' => 'liamssemakula', 'bio' => 'Promoter & squad captain. Always got the best table.'],
            ['first' => 'Zuri', 'last' => 'Kigozi', 'username' => 'zurikigozi', 'bio' => 'Digital creator, festival hopper & visual storyteller.'],
            ['first' => 'David', 'last' => 'Okello', 'username' => 'davidokello', 'bio' => 'Saxophonist, jazz lover & late-night coffee enthusiast.'],
        ];

        $otherUsers = DB::table('users')
            ->where('id', '!=', $meId)
            ->orderBy('id')
            ->limit(count($friendProfiles))
            ->get();

        $friendIds = [];
        $picPool = $assets['profile_pics'];
        foreach ($otherUsers as $idx => $u) {
            $p = $friendProfiles[$idx];
            $pic = !empty($picPool) ? $picPool[$idx % count($picPool)] : $u->profile_pic;
            $update = [
                'first_name' => $p['first'],
                'last_name' => $p['last'],
                'bio' => $p['bio'],
                'status' => $idx < 5 ? 'online' : 'offline',
                'last_seen_at' => $now->copy()->subMinutes($idx * 7),
                'reputation_score' => 140 + ($idx * 25),
                'reward_balance' => 1200 + ($idx * 350),
                'updated_at' => $now,
            ];
            if (!$u->username || str_contains((string) $u->username, '@')) {
                $exists = DB::table('users')->where('username', $p['username'])->where('id', '!=', $u->id)->exists();
                $update['username'] = $exists ? $p['username'] . $u->id : $p['username'];
            }
            if ($pic) {
                $update['profile_pic'] = $pic;
            }
            DB::table('users')->where('id', $u->id)->update($update);
            $friendIds[] = (int) $u->id;
        }

        // Enrich primary user's stats so Rewards / Promoter Wallet / Profile look alive
        DB::table('users')->where('id', $meId)->update([
            'bio' => 'Exploring Kampala nightlife, live concerts, hidden rooftops & unforgettable memories.',
            'reputation_score' => max(340, (int) ($me->reputation_score ?? 0)),
            'reward_balance' => max(4850, (int) ($me->reward_balance ?? 0)),
            'promoter_cash_balance' => max(185000, (float) ($me->promoter_cash_balance ?? 0)),
            'promoter_pending_balance' => max(45000, (float) ($me->promoter_pending_balance ?? 0)),
            'status' => 'online',
            'last_seen_at' => $now,
        ]);

        // Mutual follows between User #27 and all 12 friends
        foreach ($friendIds as $fid) {
            foreach ([[$meId, $fid], [$fid, $meId]] as [$a, $b]) {
                DB::table('user_follows')->updateOrInsert(
                    ['follower_id' => $a, 'following_id' => $b],
                    ['created_at' => $now->copy()->subDays(rand(5, 45)), 'updated_at' => $now]
                );
            }
        }

        // ------------------------------------------------------------------
        // 2. Organizers (including one owned by User #27 for Organizer Studio)
        // ------------------------------------------------------------------
        $orgLogos = $assets['organizer_logos'];
        $orgDefs = [
            ['user_id' => $meId, 'business_name' => 'Akavaako Live Studio', 'email' => 'studio@akavaako.com', 'tier' => 'elite', 'desc' => 'Flagship Kampala concerts, rooftop sessions & live experiences.'],
            ['user_id' => $friendIds[0] ?? $meId, 'business_name' => 'Nyege Nights Collective', 'email' => 'hello@nyegenights.ug', 'tier' => 'elite', 'desc' => 'East Africa’s boldest Afro-house, Amapiano & electronic music showcases.'],
            ['user_id' => $friendIds[1] ?? $meId, 'business_name' => 'Kololo Rooftop Sessions', 'email' => 'events@kololorooftop.ug', 'tier' => 'pro', 'desc' => 'Golden-hour cocktails, vinyl sets and panoramic skyline parties.'],
            ['user_id' => $friendIds[2] ?? $meId, 'business_name' => 'Lake Victoria Vibes', 'email' => 'crew@lakevibes.ug', 'tier' => 'pro', 'desc' => 'Waterfront bonfires, sunset cruises & beach festivals in Munyonyo and Entebbe.'],
            ['user_id' => $friendIds[3] ?? $meId, 'business_name' => 'AfroTaste Culinary Guild', 'email' => 'taste@afrotaste.ug', 'tier' => 'pro', 'desc' => 'Street food festivals, nyama choma markets & chef-led supper clubs.'],
            ['user_id' => $friendIds[4] ?? $meId, 'business_name' => 'Kampala Arts & Jazz House', 'email' => 'curators@klajazz.ug', 'tier' => 'pro', 'desc' => 'Contemporary gallery nights, live sax sessions and acoustic garden brunches.'],
        ];

        $organizerIds = [];
        foreach ($orgDefs as $i => $od) {
            $existing = DB::table('organizers')->where('business_name', $od['business_name'])->first();
            $logo = !empty($orgLogos) ? $orgLogos[$i % count($orgLogos)] : 'preview/place_skyline_rooftop.jpg';
            if ($existing) {
                DB::table('organizers')->where('id', $existing->id)->update([
                    'organizer_image' => $logo,
                    'description' => $od['desc'],
                    'is_verified' => 1,
                    'tier' => $od['tier'],
                    'updated_at' => $now,
                ]);
                $organizerIds[] = (int) $existing->id;
            } else {
                $organizerIds[] = (int) DB::table('organizers')->insertGetId([
                    'user_id' => $od['user_id'],
                    'tier' => $od['tier'],
                    'business_name' => $od['business_name'],
                    'business_email' => $od['email'],
                    'organizer_image' => $logo,
                    'description' => $od['desc'],
                    'is_verified' => 1,
                    'created_at' => $now->copy()->subDays(60),
                    'updated_at' => $now,
                ]);
            }
        }

        // User #27 follows organizers
        foreach ($organizerIds as $oid) {
            DB::table('organizer_followers')->updateOrInsert(
                ['organizer_id' => $oid, 'user_id' => $meId],
                ['created_at' => $now->copy()->subDays(15), 'updated_at' => $now]
            );
        }

        // ------------------------------------------------------------------
        // 3. Places (12 iconic Kampala hotspots with real GPS & photos)
        // ------------------------------------------------------------------
        $placePhotos = $assets['place_photos'];
        $placeDefs = [
            ['name' => 'Skyline Terrace Kololo', 'category' => 'Rooftop Lounge', 'area' => 'Kololo', 'address' => 'Plot 14 Upper Kololo Terrace, Kampala', 'lat' => 0.3292, 'lng' => 32.5964, 'trending' => 1, 'desc' => 'Panoramic sunset cocktails, resident Afro-house DJs, and glowing fire pits overlooking Kampala.'],
            ['name' => 'The Emerald Yard', 'category' => 'Live Music Garden', 'area' => 'Bugolobi', 'address' => '22 Luthuli Avenue, Bugolobi, Kampala', 'lat' => 0.3145, 'lng' => 32.6203, 'trending' => 1, 'desc' => 'Open-air courtyard stage surrounded by tropical palms, craft gins, and Sunday live acoustic bands.'],
            ['name' => 'Victoria Sunset Deck', 'category' => 'Waterfront Club', 'area' => 'Munyonyo', 'address' => 'Salaama Road Waterfront, Munyonyo', 'lat' => 0.2412, 'lng' => 32.6168, 'trending' => 1, 'desc' => 'Lakeside boardwalk with golden twilight bonfires, grilled tilapia, and weekend boat parties.'],
            ['name' => 'Acacia Vinyl & Coffee', 'category' => 'Listening Bar', 'area' => 'Kololo / Acacia', 'address' => 'Acacia Avenue, Kisementi, Kampala', 'lat' => 0.3358, 'lng' => 32.5855, 'trending' => 1, 'desc' => 'Specialty Ugandan pour-over coffee by day, warm vinyl jazz & neo-soul listening bar by night.'],
            ['name' => 'Hilltop Bistro Muyenga', 'category' => 'Dining & Cocktails', 'area' => 'Muyenga', 'address' => 'Tank Hill Road, Muyenga, Kampala', 'lat' => 0.2915, 'lng' => 32.6122, 'trending' => 1, 'desc' => 'Elevated dining terrace with East African fusion tapas and weekend DJ sunset sessions.'],
            ['name' => 'Kampala Art Atelier', 'category' => 'Art Gallery', 'area' => 'Nakasero', 'address' => 'Kyadondo Road, Nakasero, Kampala', 'lat' => 0.3228, 'lng' => 32.5784, 'trending' => 1, 'desc' => 'Contemporary visual arts space hosting monthly exhibition openings, poetry nights & pop-up runways.'],
            ['name' => 'Boiler Room 256', 'category' => 'Nightclub', 'area' => 'Industrial Area', 'address' => '5th Street Industrial Area, Kampala', 'lat' => 0.3121, 'lng' => 32.6012, 'trending' => 1, 'desc' => 'Raw warehouse sound system built for late-night Amapiano, Gqom & Afro-tech raves.'],
            ['name' => 'Ntinda Creators Loft', 'category' => 'Social Hub', 'area' => 'Ntinda', 'address' => 'Kisaasi Road, Ntinda, Kampala', 'lat' => 0.3541, 'lng' => 32.6145, 'trending' => 0, 'desc' => 'Creative studios, rooftop mixer space, and weekly founders & filmmakers nights.'],
            ['name' => 'Botanical Brunch Lawn', 'category' => 'Garden Cafe', 'area' => 'Entebbe', 'address' => 'Berkley Road, Entebbe', 'lat' => 0.0647, 'lng' => 32.4795, 'trending' => 1, 'desc' => 'Lush lakeside botanical gardens famous for bottomless Sunday brunches and chilled acoustic sets.'],
            ['name' => 'Nakasero Night Market', 'category' => 'Food Market', 'area' => 'Nakasero', 'address' => 'Market Square, Nakasero, Kampala', 'lat' => 0.3136, 'lng' => 32.5811, 'trending' => 1, 'desc' => 'Lantern-lit night street-food courtyard serving smoky nyama choma, rolex specials & spiced mocktails.'],
        ];

        $placeIds = [];
        foreach ($placeDefs as $i => $pl) {
            $photoPath = '/storage/' . ($placePhotos[$i % count($placePhotos)] ?? 'preview/place_skyline_rooftop.jpg');
            $existing = DB::table('places')->where('name', $pl['name'])->first();
            if ($existing) {
                DB::table('places')->where('id', $existing->id)->update([
                    'photo_url' => $photoPath,
                    'description' => $pl['desc'],
                    'trending' => $pl['trending'],
                    'updated_at' => $now,
                ]);
                $placeIds[] = (int) $existing->id;
            } else {
                $placeIds[] = (int) DB::table('places')->insertGetId([
                    'name' => $pl['name'],
                    'category' => $pl['category'],
                    'area' => $pl['area'],
                    'address' => $pl['address'],
                    'latitude' => $pl['lat'],
                    'longitude' => $pl['lng'],
                    'photo_url' => $photoPath,
                    'description' => $pl['desc'],
                    'trending' => $pl['trending'],
                    'claimed' => $i < 4 ? 1 : 0,
                    'claimed_by' => $i < 4 ? $meId : null,
                    'created_at' => $now->copy()->subDays(30 - $i),
                    'updated_at' => $now,
                ]);
            }
        }

        // ------------------------------------------------------------------
        // 4. Flagship Events spanning 3 FULL MONTHS (past 20d -> live today -> next 75d)
        // ------------------------------------------------------------------
        $eventPosters = $assets['event_posters'];
        $eventDefs = [
            // LIVE TODAY (3 events for PULSE, Vibe Map, Check-in & Matching!)
            ['day_offset' => 0, 'name' => 'Kampala Afrobeats Mainstage Live', 'cat' => 'Music', 'venue' => 'Kololo Airstrip', 'loc' => 'Kololo, Kampala', 'lat' => 0.3285, 'lng' => 32.5931, 'reg' => 50000, 'vip' => 120000, 'vvip' => 250000, 'boost' => 1, 'img' => 'preview/afrobeats_mainstage.jpg', 'desc' => 'The biggest night in East African music — live band headliners, blazing stage lighting, food village, and nonstop Afrobeats & Afro-fusion till sunrise.'],
            ['day_offset' => 0, 'name' => 'Golden Hour Rooftop Grooves', 'cat' => 'Nightlife', 'venue' => 'Skyline Terrace Kololo', 'loc' => 'Kololo, Kampala', 'lat' => 0.3292, 'lng' => 32.5964, 'reg' => 35000, 'vip' => 90000, 'vvip' => 180000, 'boost' => 1, 'img' => 'preview/rooftop_golden_hour.jpg', 'desc' => 'Signature sunset cocktails, curated Afro-house vinyl sets, and unbeatable Kampala skyline views with the city’s best crowd.'],
            ['day_offset' => 0, 'name' => 'Amapiano Boiler Warehouse 256', 'cat' => 'Nightlife', 'venue' => 'Boiler Room 256', 'loc' => 'Industrial Area, Kampala', 'lat' => 0.3121, 'lng' => 32.6012, 'reg' => 40000, 'vip' => 100000, 'vvip' => 200000, 'boost' => 1, 'img' => 'preview/amapiano_warehouse.jpg', 'desc' => '360-degree DJ booth in the middle of the crowd, heavy log-drum basslines, emerald laser rigs, and surprise guest selectors all night.'],

            // THIS WEEK & NEXT 2 WEEKS (Late Nov / Early Dec)
            ['day_offset' => 2, 'name' => 'Lake Victoria Bonfire & Tides', 'cat' => 'Music', 'venue' => 'Victoria Sunset Deck', 'loc' => 'Munyonyo, Kampala', 'lat' => 0.2412, 'lng' => 32.6168, 'reg' => 45000, 'vip' => 110000, 'vvip' => 220000, 'boost' => 1, 'img' => 'preview/lake_victoria_bonfire.jpg', 'desc' => 'Barefoot beach vibes on the shores of Lake Victoria with glowing bonfires, live percussions, chilled cocktails, and sunset DJ sets.'],
            ['day_offset' => 4, 'name' => 'Grill & Chill Nyama Choma Fest', 'cat' => 'Food & Drink', 'venue' => 'Uganda Museum Gardens', 'loc' => 'Kira Road, Kampala', 'lat' => 0.3396, 'lng' => 32.5839, 'reg' => 25000, 'vip' => 70000, 'vvip' => 150000, 'boost' => 0, 'img' => 'preview/nyama_choma_fest.jpg', 'desc' => '30+ artisanal grill masters, craft mocktails, smoky nyama choma platters, acoustic sets, and family-friendly picnic lawns.'],
            ['day_offset' => 6, 'name' => 'Sunday Botanical Brunch & Live Band', 'cat' => 'Food & Drink', 'venue' => 'The Emerald Yard', 'loc' => 'Bugolobi, Kampala', 'lat' => 0.3145, 'lng' => 32.6203, 'reg' => 60000, 'vip' => 130000, 'vvip' => 240000, 'boost' => 1, 'img' => 'preview/sunday_garden_brunch.jpg', 'desc' => 'Bottomless tropical mimosas, chef brunch stations, lush garden loungers, and soulful live band grooves all Sunday afternoon.'],
            ['day_offset' => 9, 'name' => 'Midnight Sax & Vinyl Lounge', 'cat' => 'Arts & Culture', 'venue' => 'Acacia Vinyl & Coffee', 'loc' => 'Kisementi, Kampala', 'lat' => 0.3358, 'lng' => 32.5855, 'reg' => 30000, 'vip' => 75000, 'vvip' => 140000, 'boost' => 0, 'img' => 'preview/vinyl_jazz_lounge.jpg', 'desc' => 'Intimate candlelit evening of live jazz saxophone, rare East African vinyl pressings, espresso martinis, and warm conversation.'],
            ['day_offset' => 12, 'name' => 'Afro-Future Runway & Streetwear Night', 'cat' => 'Fashion', 'venue' => 'Kampala Art Atelier', 'loc' => 'Nakasero, Kampala', 'lat' => 0.3228, 'lng' => 32.5784, 'reg' => 55000, 'vip' => 140000, 'vvip' => 300000, 'boost' => 1, 'img' => 'preview/kampala_fashion_week.jpg', 'desc' => 'Twelve East African streetwear & haute couture designers unveil bold seasonal collections followed by an electric runway afterparty.'],
            ['day_offset' => 16, 'name' => 'Kampala Laughs: Stand-Up Special', 'cat' => 'Comedy', 'venue' => 'National Theatre', 'loc' => 'Central, Kampala', 'lat' => 0.3156, 'lng' => 32.5877, 'reg' => 30000, 'vip' => 80000, 'vvip' => 160000, 'boost' => 0, 'img' => 'preview/comedy_roast_night.jpg', 'desc' => 'Uganda’s sharpest stand-up comics take the mic for an unfiltered night of storytelling, crowd work, and nonstop laughter.'],

            // MONTH 2 (Mid-Dec -> Mid-Jan)
            ['day_offset' => 22, 'name' => 'Sunrise Run, Yoga & Matcha Club', 'cat' => 'Wellness', 'venue' => 'Hilltop Bistro Muyenga', 'loc' => 'Muyenga, Kampala', 'lat' => 0.2915, 'lng' => 32.6122, 'reg' => 20000, 'vip' => 50000, 'vvip' => null, 'boost' => 0, 'img' => 'preview/sunrise_wellness_run.jpg', 'desc' => '5K scenic hill run at sunrise followed by guided mobility flow, iced matcha lattes, smoothie bowls, and chill lo-fi beats.'],
            ['day_offset' => 28, 'name' => 'Creators & Founders Night Mixer', 'cat' => 'Networking', 'venue' => 'Ntinda Creators Loft', 'loc' => 'Ntinda, Kampala', 'lat' => 0.3541, 'lng' => 32.6145, 'reg' => 25000, 'vip' => 65000, 'vvip' => null, 'boost' => 0, 'img' => 'preview/tech_founders_mixer.jpg', 'desc' => 'Connect with Kampala’s fastest-growing designers, founders, filmmakers, and creators over rooftop drinks and lightning demos.'],
            ['day_offset' => 34, 'name' => 'Holiday Twilight Market & Carols', 'cat' => 'Food & Drink', 'venue' => 'Nakasero Night Market', 'loc' => 'Nakasero, Kampala', 'lat' => 0.3136, 'lng' => 32.5811, 'reg' => 15000, 'vip' => 45000, 'vvip' => null, 'boost' => 0, 'img' => 'preview/nyama_choma_fest.jpg', 'desc' => 'Festive lantern-lit craft bazaar, local artisan gifts, spiced mulled drinks, live choir harmonies, and gourmet street food.'],
            ['day_offset' => 38, 'name' => 'Akavaako New Year Countdown Gala', 'cat' => 'Music', 'venue' => 'Serena Gardens', 'loc' => 'Nakasero, Kampala', 'lat' => 0.3194, 'lng' => 32.5861, 'reg' => 80000, 'vip' => 180000, 'vvip' => 400000, 'boost' => 1, 'img' => 'preview/nye_fireworks_gala.jpg', 'desc' => 'Ring in 2027 under dazzling midnight fireworks with top African headliners, champagne towers, VIP cabanas, and non-stop celebration.'],
            ['day_offset' => 45, 'name' => 'New Year Lakeside Reset & DJ Sunset', 'cat' => 'Wellness', 'venue' => 'Botanical Brunch Lawn', 'loc' => 'Entebbe', 'lat' => 0.0647, 'lng' => 32.4795, 'reg' => 45000, 'vip' => 100000, 'vvip' => 190000, 'boost' => 0, 'img' => 'preview/lake_victoria_bonfire.jpg', 'desc' => 'Start the year right by the water with guided breathwork, fresh tropical plates, and mellow organic-house grooves into sunset.'],

            // MONTH 3 (Mid-Jan -> Late Feb)
            ['day_offset' => 54, 'name' => 'East African Vinyl & Afro-Soul Night', 'cat' => 'Music', 'venue' => 'The Emerald Yard', 'loc' => 'Bugolobi, Kampala', 'lat' => 0.3145, 'lng' => 32.6203, 'reg' => 35000, 'vip' => 85000, 'vvip' => 160000, 'boost' => 0, 'img' => 'preview/vinyl_jazz_lounge.jpg', 'desc' => 'Celebrating timeless East African soul, funk, and modern Afro-R&B with all-vinyl selectors and live horn improvisations.'],
            ['day_offset' => 62, 'name' => 'Kampala Street Art & Gallery Jam', 'cat' => 'Arts & Culture', 'venue' => 'Kampala Art Atelier', 'loc' => 'Nakasero, Kampala', 'lat' => 0.3228, 'lng' => 32.5784, 'reg' => 30000, 'vip' => 75000, 'vvip' => 150000, 'boost' => 0, 'img' => 'preview/kampala_fashion_week.jpg', 'desc' => 'Live mural painting, digital projection art, indie fashion pop-ups, and an open courtyard DJ showcase.'],
            ['day_offset' => 70, 'name' => 'Valentines Rooftop Candlelight Jazz', 'cat' => 'Arts & Culture', 'venue' => 'Skyline Terrace Kololo', 'loc' => 'Kololo, Kampala', 'lat' => 0.3292, 'lng' => 32.5964, 'reg' => 65000, 'vip' => 150000, 'vvip' => 320000, 'boost' => 1, 'img' => 'preview/rooftop_golden_hour.jpg', 'desc' => 'Romantic candlelit skyline evening featuring live jazz quartets, curated tasting menus, and signature rose cocktails.'],
            ['day_offset' => 78, 'name' => 'Kampala Summer Soundclash Festival', 'cat' => 'Music', 'venue' => 'Kololo Airstrip', 'loc' => 'Kololo, Kampala', 'lat' => 0.3285, 'lng' => 32.5931, 'reg' => 55000, 'vip' => 135000, 'vvip' => 280000, 'boost' => 1, 'img' => 'preview/afrobeats_mainstage.jpg', 'desc' => 'Two stages, 20 DJs and live performers battling across Afrobeats, Dancehall, and Amapiano in a massive open-air festival finale.'],

            // RECENT PAST EVENTS (for Event Passport Stamps, Memories & Aftermovies!)
            ['day_offset' => -14, 'name' => 'Nyege Warm-Up Sessions Kampala', 'cat' => 'Music', 'venue' => 'Boiler Room 256', 'loc' => 'Industrial Area, Kampala', 'lat' => 0.3121, 'lng' => 32.6012, 'reg' => 40000, 'vip' => 95000, 'vvip' => 180000, 'boost' => 0, 'img' => 'preview/amapiano_warehouse.jpg', 'desc' => 'High-energy warm-up edition featuring Uganda’s underground electronic pioneers and guest percussionists.'],
            ['day_offset' => -7, 'name' => 'Entebbe Sunset Yacht & Beach Social', 'cat' => 'Nightlife', 'venue' => 'Victoria Sunset Deck', 'loc' => 'Munyonyo, Kampala', 'lat' => 0.2412, 'lng' => 32.6168, 'reg' => 75000, 'vip' => 160000, 'vvip' => 300000, 'boost' => 0, 'img' => 'preview/lake_victoria_bonfire.jpg', 'desc' => 'Golden sunset cruise across Lake Victoria docking right into a glowing beachfront afterparty.'],
        ];

        $seededEventIds = [];
        foreach ($eventDefs as $i => $ed) {
            $dateStr = $now->copy()->addDays($ed['day_offset'])->toDateString();
            $orgId = $organizerIds[$i % count($organizerIds)];
            $existing = DB::table('events')->where('event_name', $ed['name'])->first();
            $payload = [
                'event_name' => $ed['name'],
                'category' => $ed['cat'],
                'organizer_id' => $orgId,
                'location' => $ed['loc'],
                'venue' => $ed['venue'],
                'latitude' => $ed['lat'],
                'longitude' => $ed['lng'],
                'city' => 'Kampala',
                'country' => 'Uganda',
                'geohash' => 's8p0' . substr(md5($ed['name']), 0, 4),
                'event_date' => $dateStr,
                'start_time' => $ed['day_offset'] === 0 ? '16:00:00' : '18:00:00',
                'end_time' => '23:59:00',
                'description' => $ed['desc'],
                'ticket_instructions' => 'Show your Akavaako QR pass at the express entrance gate. Doors open 1 hour before main set.',
                'event_image' => $ed['img'],
                'regular_price' => $ed['reg'],
                'regular_quantity' => 250,
                'vip_price' => $ed['vip'],
                'vip_quantity' => 80,
                'vvip_price' => $ed['vvip'],
                'vvip_quantity' => $ed['vvip'] ? 25 : null,
                'is_boosted' => $ed['boost'],
                'boosted_until' => $ed['boost'] ? $now->copy()->addDays(30) : null,
                'updated_at' => $now,
            ];

            if ($existing) {
                DB::table('events')->where('id', $existing->id)->update($payload);
                $eid = (int) $existing->id;
            } else {
                $payload['created_at'] = $now->copy()->subDays(max(1, 30 - $i));
                $eid = (int) DB::table('events')->insertGetId($payload);
            }
            $seededEventIds[] = $eid;

            // Event media gallery (2 photos per event)
            if (DB::table('event_media')->where('event_id', $eid)->count() === 0) {
                DB::table('event_media')->insert([
                    ['event_id' => $eid, 'path' => $ed['img'], 'type' => 'image', 'order' => 0, 'width' => 900, 'height' => 1200, 'created_at' => $now, 'updated_at' => $now],
                    ['event_id' => $eid, 'path' => $eventPosters[($i + 3) % count($eventPosters)], 'type' => 'image', 'order' => 1, 'width' => 900, 'height' => 1200, 'created_at' => $now, 'updated_at' => $now],
                ]);
            }

            // Event likes & comments for rich engagement counts
            $likerSlice = array_slice($friendIds, 0, min(8, count($friendIds)));
            foreach ($likerSlice as $uid) {
                DB::table('likes')->updateOrInsert(
                    ['user_id' => $uid, 'event_id' => $eid],
                    ['created_at' => $now->copy()->subDays(rand(1, 10)), 'updated_at' => $now]
                );
            }
            if (DB::table('event_comments')->where('event_id', $eid)->count() < 2 && count($friendIds) >= 2) {
                DB::table('event_comments')->insert([
                    ['event_id' => $eid, 'user_id' => $friendIds[$i % count($friendIds)], 'comment' => 'Already locked in VIP passes with the squad! Cannot wait for this one.', 'created_at' => $now->copy()->subHours(6), 'updated_at' => $now],
                    ['event_id' => $eid, 'user_id' => $friendIds[($i + 1) % count($friendIds)], 'comment' => 'The lineup and venue setup look insane — see everyone at golden hour!', 'created_at' => $now->copy()->subHours(2), 'updated_at' => $now],
                ]);
            }
        }

        // Saved events for User #27
        foreach (array_slice($seededEventIds, 0, 6) as $eid) {
            DB::table('saved_events')->updateOrInsert(
                ['user_id' => $meId, 'event_id' => $eid],
                ['created_at' => $now->copy()->subDays(2), 'updated_at' => $now]
            );
        }

        // ------------------------------------------------------------------
        // 5. Trends spanning 3 FULL MONTHS (36 trends across past 90 days -> today!)
        // ------------------------------------------------------------------
        $trendPhotos = $assets['trend_photos'];
        $trendCaptions = [
            'The energy at Kololo main stage tonight is UNREAL — bass hitting your chest and every single person singing word for word! #KampalaNights #Afrobeats',
            'Golden hour cocktails hit completely different from the 9th floor terrace. Best sunset playlist in the city right now #KololoRooftop #SunsetVibes',
            'When the log drums drop at Boiler Room 256 and the entire warehouse moves as one. Still recovering from last night! #AmapianoUG #Nightlife',
            'Bonfire crackle, cool Lake Victoria breeze, and our favourite selectors spinning till 3AM. Weekend officially peaked #Munyonyo #LakeVibes',
            'Streetwear check outside the Afro-Future runway! Kampala creatives came dressed like it’s Paris & Lagos combined #KampalaFashion #FitCheck',
            'Charcoal-grilled nyama choma + chilled passion mocktail + live acoustic guitar in the gardens. Peak Sunday energy #NyamaChomaFest #FoodieUG',
            'Candlelit saxophone solos on Acacia Ave — if you haven’t experienced Midnight Vinyl night yet, put it at the top of your list #KampalaJazz',
            'Bottomless brunch with the day-ones at The Emerald Yard! Sun is out, band is locked in, vibes are 10/10 #SundayBrunch #Bugolobi',
            '5K Muyenga hill run done before 8AM, now rewarding ourselves with iced matcha and rooftop views #WellnessClub #KampalaRunners',
            'Met so many brilliant founders, photographers and filmmakers at the Ntinda Creators Loft tonight. This community is special #KampalaCreators',
            'Counting down the days to the Akavaako New Year Countdown Gala! Our squad already locked in a VIP table #NYE2027 #KampalaEvents',
            'Throwback to the Entebbe sunset yacht social — golden skies over the lake and nonstop dancehall & Afro-house #Entebbe #WeekendRecap',
            'Front row POV during the surprise guest performance! Hands down the best concert production we’ve seen all quarter #LiveMusicUG',
            'Nothing beats live comedy at the National Theatre on a Friday night — my ribs still hurt from laughing #KampalaLaughs',
            'Behind the scenes soundcheck before gates open! The lighting rig tonight is pure cinema #AkavaakoPulse #Backstage',
            'Spotted the coolest mural installations at Kampala Art Atelier tonight. Every corner is photo-worthy #ArtKampala #Culture',
            'Holiday twilight market smells like spiced ginger, grilled skewers, and pure joy. Grabbed handmade jewellery too #NightMarket',
            'Testing out the new sound system ahead of Summer Soundclash — Kampala is NOT ready for this lineup #SoundclashUG',
        ];

        $trendTagSets = [
            ['Afrobeats', 'KampalaNights', 'LiveMusic'],
            ['Rooftop', 'Cocktails', 'Sunset'],
            ['Amapiano', 'Nightlife', 'DJSet'],
            ['BeachParty', 'LakeVictoria', 'Weekend'],
            ['Fashion', 'Streetwear', 'FitCheck'],
            ['Foodie', 'NyamaChoma', 'SundayBrunch'],
            ['Jazz', 'Vinyl', 'Culture'],
            ['Wellness', 'RunClub', 'Matcha'],
        ];

        $seededTrendIds = [];
        // Replace old Lorem Ipsum trends with crisp 3-month spanning preview trends if not already seeded
        $existingPreviewTrends = DB::table('trends')->where('caption', 'like', '%#KampalaNights%')->count();
        if ($existingPreviewTrends < 10) {
            // Keep real user-created trends, clean out old Faker "Trend #..." lorem ipsum clutter
            $loremIds = DB::table('trends')->where('caption', 'like', 'Trend #%')->pluck('id')->all();
            if (!empty($loremIds)) {
                DB::table('trend_media')->whereIn('trend_id', $loremIds)->delete();
                DB::table('trend_likes')->whereIn('trend_id', $loremIds)->delete();
                DB::table('trend_comments')->whereIn('trend_id', $loremIds)->delete();
                DB::table('trend_saves')->whereIn('trend_id', $loremIds)->delete();
                DB::table('trend_shares')->whereIn('trend_id', $loremIds)->delete();
                DB::table('trends')->whereIn('id', $loremIds)->delete();
            }

            // Insert 36 trends evenly spanning 90 days (3 full months: 0 days ago -> 89 days ago)
            for ($t = 0; $t < 36; $t++) {
                $daysAgo = (int) round(($t / 35) * 89);
                $createdAt = $now->copy()->subDays($daysAgo)->subHours(rand(0, 12));
                $authorId = $t % 6 === 0 ? $meId : $friendIds[$t % count($friendIds)];
                $linkedEventId = $seededEventIds[$t % count($seededEventIds)];
                $caption = $trendCaptions[$t % count($trendCaptions)];
                if ($t >= count($trendCaptions)) {
                    $caption = $caption . ' · Vol. ' . ($t - count($trendCaptions) + 2);
                }
                $primaryImg = $trendPhotos[$t % count($trendPhotos)];
                $secondaryImg = $trendPhotos[($t + 5) % count($trendPhotos)];

                $tid = (int) DB::table('trends')->insertGetId([
                    'user_id' => $authorId,
                    'event_id' => $linkedEventId,
                    'caption' => $caption,
                    'image' => $primaryImg,
                    'is_sponsored' => $t % 9 === 0 ? 1 : 0,
                    'boost_level' => $t < 6 ? 2 : 0,
                    'boost_expires_at' => $t < 6 ? $now->copy()->addDays(14) : null,
                    'location' => ['Kololo, Kampala', 'Bugolobi, Kampala', 'Munyonyo, Kampala', 'Nakasero, Kampala', 'Muyenga, Kampala', 'Entebbe'][$t % 6],
                    'interest_tags' => json_encode($trendTagSets[$t % count($trendTagSets)]),
                    'is_editors_pick' => $t < 8 ? 1 : 0,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);
                $seededTrendIds[] = $tid;

                // Attach 1-2 carousel photos to every trend
                $mediaRows = [
                    ['trend_id' => $tid, 'path' => $primaryImg, 'type' => 'image', 'order' => 0, 'width' => 900, 'height' => 1200, 'created_at' => $createdAt, 'updated_at' => $createdAt],
                ];
                if ($t % 2 === 0) {
                    $mediaRows[] = ['trend_id' => $tid, 'path' => $secondaryImg, 'type' => 'image', 'order' => 1, 'width' => 900, 'height' => 1200, 'created_at' => $createdAt, 'updated_at' => $createdAt];
                }
                DB::table('trend_media')->insert($mediaRows);

                // Likes, saves, shares & comments
                $likeUsers = array_slice($friendIds, 0, rand(4, min(10, count($friendIds))));
                foreach ($likeUsers as $lu) {
                    DB::table('trend_likes')->updateOrInsert(
                        ['trend_id' => $tid, 'user_id' => $lu],
                        ['created_at' => $createdAt->copy()->addMinutes(15), 'updated_at' => $createdAt]
                    );
                }
                if ($t < 10) {
                    DB::table('trend_saves')->updateOrInsert(
                        ['trend_id' => $tid, 'user_id' => $meId],
                        ['created_at' => $createdAt->copy()->addMinutes(20), 'updated_at' => $createdAt]
                    );
                }
                DB::table('trend_comments')->insert([
                    ['trend_id' => $tid, 'user_id' => $friendIds[($t + 2) % count($friendIds)], 'comment' => 'The atmosphere in this shot is unmatched! Pulling up to the next edition for sure.', 'created_at' => $createdAt->copy()->addMinutes(30), 'updated_at' => $createdAt],
                    ['trend_id' => $tid, 'user_id' => $friendIds[($t + 4) % count($friendIds)], 'comment' => 'Save me a spot front row next weekend!', 'created_at' => $createdAt->copy()->addHours(1), 'updated_at' => $createdAt],
                ]);
            }
        } else {
            $seededTrendIds = DB::table('trends')->orderByDesc('id')->limit(20)->pluck('id')->map(fn($x) => (int) $x)->all();
        }

        // ------------------------------------------------------------------
        // 6. Hashtags, Live 45-Min Posts / Postcards & 24-Hour Moments + Experiences
        // ------------------------------------------------------------------
        $hashtagNames = ['KampalaNights', 'AfroHouse', 'WeekendVibes', 'KololoRooftop', 'NyamaChoma', 'LiveMusicUG', 'AkavaakoPulse', 'SunsetSessions', 'FitCheck', 'LakeVictoria'];
        $hashtagIds = [];
        foreach ($hashtagNames as $tag) {
            $row = DB::table('hashtags')->where('tag', strtolower($tag))->first();
            if ($row) {
                $hashtagIds[$tag] = (int) $row->id;
            } else {
                $hashtagIds[$tag] = (int) DB::table('hashtags')->insertGetId([
                    'tag' => strtolower($tag),
                    'usages_count' => rand(14, 95),
                    'created_at' => $now->copy()->subDays(10),
                    'updated_at' => $now,
                ]);
            }
        }

        $postcardPhotos = $assets['postcard_photos'];
        $seededPostcardIds = [];

        // Live Posts / Postcards (kind = 'postcard', kept active for 7 days so preview stays populated)
        if (DB::table('postcards')->where('kind', 'postcard')->where('expires_at', '>', $now)->count() < 8) {
            $livePostsData = [
                ['caption' => 'Just landed at Skyline Terrace Kololo and the sunset is glowing pure orange! Who’s pulling up? #KololoRooftop #SunsetSessions', 'loc' => 'Kololo, Kampala', 'recap' => 0, 'tags' => ['KololoRooftop', 'SunsetSessions']],
                ['caption' => 'Soundcheck at Kololo Airstrip is shaking the whole street — tonight is going down in history #KampalaNights #LiveMusicUG', 'loc' => 'Kololo Airstrip', 'recap' => 0, 'tags' => ['KampalaNights', 'LiveMusicUG']],
                ['caption' => 'Grabbed smoky nyama choma skewers & chilled passion juice at Uganda Museum Gardens. Queue is moving super fast! #NyamaChoma #WeekendVibes', 'loc' => 'Uganda Museum Gardens', 'recap' => 0, 'tags' => ['NyamaChoma', 'WeekendVibes']],
                ['caption' => 'Boiler Room 256 doors just opened and the DJ is already dropping unreleased Amapiano heat #AfroHouse #AkavaakoPulse', 'loc' => 'Industrial Area, Kampala', 'recap' => 0, 'tags' => ['AfroHouse', 'AkavaakoPulse']],
                ['caption' => 'Sunday brunch tables filling up fast at The Emerald Yard — live saxophonist starts at 3PM! #WeekendVibes #LiveMusicUG', 'loc' => 'Bugolobi, Kampala', 'recap' => 0, 'tags' => ['WeekendVibes', 'LiveMusicUG']],
                ['caption' => 'Recap from Nyege Warm-Up Sessions: zero sleep, maximum joy, best crowd in Kampala #KampalaNights #AfroHouse', 'loc' => 'Boiler Room 256', 'recap' => 1, 'tags' => ['KampalaNights', 'AfroHouse']],
                ['caption' => 'Entebbe Sunset Yacht recap — golden water, great music, and new friends for life #LakeVictoria #SunsetSessions', 'loc' => 'Munyonyo Waterfront', 'recap' => 1, 'tags' => ['LakeVictoria', 'SunsetSessions']],
                ['caption' => 'Pre-game fit check before Afro-Future Runway! Rate the look 1-10 #FitCheck #KampalaNights', 'loc' => 'Nakasero, Kampala', 'recap' => 0, 'tags' => ['FitCheck', 'KampalaNights']],
                ['caption' => 'Late night pour-over & jazz vinyl at Acacia — calmest vibe in the city right now #WeekendVibes', 'loc' => 'Kisementi, Kampala', 'recap' => 0, 'tags' => ['WeekendVibes']],
                ['caption' => 'Our whole crew just unlocked the Squad Drop perk for Afrobeats Mainstage! Free tokens incoming #AkavaakoPulse #KampalaNights', 'loc' => 'Kololo, Kampala', 'recap' => 1, 'tags' => ['AkavaakoPulse', 'KampalaNights']],
            ];

            foreach ($livePostsData as $i => $lp) {
                $uid = $i % 3 === 0 ? $meId : $friendIds[$i % count($friendIds)];
                $eid = $seededEventIds[$i % count($seededEventIds)];
                $pid = $placeIds[$i % count($placeIds)];
                $pubAt = $now->copy()->subMinutes(($i + 1) * 4);
                $pcId = (int) DB::table('postcards')->insertGetId([
                    'user_id' => $uid,
                    'event_id' => $eid,
                    'place_id' => $pid,
                    'kind' => 'postcard',
                    'caption' => $lp['caption'],
                    'privacy' => 'public',
                    'is_recap' => $lp['recap'],
                    'verified_attendance' => $lp['recap'] ? 1 : ($i < 4 ? 1 : 0),
                    'location' => $lp['loc'],
                    'published_at' => $pubAt,
                    'expires_at' => $now->copy()->addDays(7),
                    'created_at' => $pubAt,
                    'updated_at' => $pubAt,
                ]);
                $seededPostcardIds[] = $pcId;

                DB::table('postcard_media')->insert([
                    'postcard_id' => $pcId,
                    'path' => $postcardPhotos[$i % count($postcardPhotos)],
                    'type' => 'image',
                    'order' => 0,
                    'created_at' => $pubAt,
                    'updated_at' => $pubAt,
                ]);

                foreach ($lp['tags'] as $tg) {
                    if (isset($hashtagIds[$tg])) {
                        DB::table('hashtag_postcard')->updateOrInsert(['postcard_id' => $pcId, 'hashtag_id' => $hashtagIds[$tg]]);
                    }
                }
                foreach (array_slice($friendIds, 0, rand(3, 7)) as $lu) {
                    DB::table('postcard_likes')->updateOrInsert(
                        ['postcard_id' => $pcId, 'user_id' => $lu],
                        ['created_at' => $pubAt, 'updated_at' => $pubAt]
                    );
                }
                DB::table('postcard_comments')->insert([
                    'postcard_id' => $pcId,
                    'user_id' => $friendIds[($i + 1) % count($friendIds)],
                    'comment' => 'On my way in 15 mins — save a table!',
                    'created_at' => $pubAt->copy()->addMinute(),
                    'updated_at' => $pubAt->copy()->addMinute(),
                ]);
            }
        } else {
            $seededPostcardIds = DB::table('postcards')->where('kind', 'postcard')->pluck('id')->map(fn($x) => (int) $x)->all();
        }

        // 24-Hour Moments / Stories (kind = 'experience' in postcards + legacy experiences table)
        if (DB::table('postcards')->where('kind', 'experience')->where('expires_at', '>', $now)->count() < 8) {
            $momentUsers = array_merge([$meId], array_slice($friendIds, 0, 7));
            $momentCaptions = [
                'Gates just opened at Kololo Airstrip!',
                'Golden hour view from Skyline Terrace',
                'Soundcheck sneak peek before the crowd arrives',
                'Sunday brunch spread looking unreal',
                'Bonfire lit down by Lake Victoria',
                'Vinyl spinning live on Acacia Ave',
                'Crew fit check before heading out tonight',
                'Stage lights going crazy right now!',
            ];
            foreach ($momentUsers as $i => $uid) {
                $pubAt = $now->copy()->subMinutes(15 + $i * 18);
                $mId = (int) DB::table('postcards')->insertGetId([
                    'user_id' => $uid,
                    'event_id' => $seededEventIds[$i % count($seededEventIds)],
                    'place_id' => $placeIds[$i % count($placeIds)],
                    'kind' => 'experience',
                    'caption' => $momentCaptions[$i % count($momentCaptions)],
                    'privacy' => 'public',
                    'is_recap' => 0,
                    'verified_attendance' => 1,
                    'location' => 'Kampala',
                    'published_at' => $pubAt,
                    'expires_at' => $now->copy()->addDays(3),
                    'created_at' => $pubAt,
                    'updated_at' => $pubAt,
                ]);
                DB::table('postcard_media')->insert([
                    'postcard_id' => $mId,
                    'path' => $assets['experience_photos'][$i % count($assets['experience_photos'])],
                    'type' => 'image',
                    'order' => 0,
                    'created_at' => $pubAt,
                    'updated_at' => $pubAt,
                ]);
            }
        }

        // Also seed legacy experiences table
        if (DB::table('experiences')->count() < 6) {
            foreach (array_slice(array_merge([$meId], $friendIds), 0, 8) as $i => $uid) {
                DB::table('experiences')->insert([
                    'user_id' => $uid,
                    'media_path' => $assets['experience_photos'][$i % count($assets['experience_photos'])],
                    'media_type' => 'image',
                    'caption' => 'Live moment from Kampala tonight #' . ($i + 1),
                    'expires_at' => $now->copy()->addDays(3),
                    'created_at' => $now->copy()->subHours($i + 1),
                    'updated_at' => $now,
                ]);
            }
        }

        // ------------------------------------------------------------------
        // 7. Memories (User #27 + Friends across the past 3 months)
        // ------------------------------------------------------------------
        if (DB::table('memories')->count() < 10) {
            $memoryPhotos = $assets['memory_photos'];
            $memoriesData = [
                ['uid' => $meId, 'intent' => 'event_recap', 'title' => 'Nyege Warm-Up Night', 'note' => 'Front row with the entire crew — easily the loudest bass and happiest crowd of the season.', 'days' => 14],
                ['uid' => $meId, 'intent' => 'event_recap', 'title' => 'Entebbe Sunset Yacht', 'note' => 'Watching the sun melt into Lake Victoria while Afro-house echoed off the water.', 'days' => 7],
                ['uid' => $meId, 'intent' => 'postcard', 'title' => 'Rooftop Golden Hour', 'note' => 'Spontaneous Friday cocktails at Skyline Terrace that turned into a 2AM dance floor.', 'days' => 24],
                ['uid' => $meId, 'intent' => 'freeform', 'title' => 'Sunday Vinyl & Coffee', 'note' => 'Slow afternoon spinning classic Ugandan soul records and catching up with old friends.', 'days' => 38],
                ['uid' => $meId, 'intent' => 'event_recap', 'title' => 'Kampala Street Food Crawl', 'note' => 'Sampled five different nyama choma spots in one night — zero regrets.', 'days' => 55],
                ['uid' => $meId, 'intent' => 'freeform', 'title' => 'Botanical Brunch Crew', 'note' => 'Best Sunday energy in months under the trees at The Emerald Yard.', 'days' => 72],
                ['uid' => $friendIds[0] ?? $meId, 'intent' => 'event_recap', 'title' => 'Backstage at Boiler Room 256', 'note' => 'Opening set energy was unreal from track one.', 'days' => 11],
                ['uid' => $friendIds[1] ?? $meId, 'intent' => 'postcard', 'title' => 'Lakefront Bonfire Magic', 'note' => 'Acoustic guitars and starry skies down in Munyonyo.', 'days' => 19],
                ['uid' => $friendIds[2] ?? $meId, 'intent' => 'event_recap', 'title' => 'Runway Afterparty Glow', 'note' => 'Everyone stepped out in their sharpest Kampala streetwear.', 'days' => 29],
                ['uid' => $friendIds[3] ?? $meId, 'intent' => 'freeform', 'title' => 'Morning Run Club Victory', 'note' => 'Conquered Tank Hill then demolished iced matchas.', 'days' => 42],
            ];
            foreach ($memoriesData as $i => $md) {
                $mDate = $now->copy()->subDays($md['days']);
                $memId = (int) DB::table('memories')->insertGetId([
                    'user_id' => $md['uid'],
                    'event_id' => $seededEventIds[$i % count($seededEventIds)],
                    'intent' => $md['intent'],
                    'title' => $md['title'],
                    'note' => $md['note'],
                    'privacy' => 'public',
                    'memory_date' => $mDate->toDateString(),
                    'created_at' => $mDate,
                    'updated_at' => $mDate,
                ]);
                DB::table('memory_media')->insert([
                    ['memory_id' => $memId, 'path' => $memoryPhotos[$i % count($memoryPhotos)], 'type' => 'image', 'order' => 0, 'created_at' => $mDate, 'updated_at' => $mDate],
                    ['memory_id' => $memId, 'path' => $memoryPhotos[($i + 4) % count($memoryPhotos)], 'type' => 'image', 'order' => 1, 'created_at' => $mDate, 'updated_at' => $mDate],
                ]);
                if (!empty($seededPostcardIds)) {
                    DB::table('memory_postcards')->updateOrInsert(
                        ['memory_id' => $memId, 'postcard_id' => $seededPostcardIds[$i % count($seededPostcardIds)]],
                        ['created_at' => $mDate, 'updated_at' => $mDate]
                    );
                }
            }
        }

        // ------------------------------------------------------------------
        // 8. Daily Plans & Invitations (My Timeline, Plans, Friends Timeline)
        // ------------------------------------------------------------------
        if (DB::table('daily_plans')->count() < 6) {
            $planDefs = [
                ['uid' => $meId, 'title' => 'Pre-game at Skyline Terrace', 'sub' => 'Kololo', 'desc' => 'Meeting at 6PM for sunset cocktails before heading to Afrobeats Mainstage.', 'loc' => 'Skyline Terrace Kololo', 'days' => 0, 'hour' => 18, 'kind' => 'venue', 'vis' => 'public'],
                ['uid' => $meId, 'title' => 'Afrobeats Mainstage Squad Linkup', 'sub' => 'Kololo Airstrip', 'desc' => 'VIP gate meetup right by the main orange arch.', 'loc' => 'Kololo Airstrip', 'days' => 0, 'hour' => 21, 'kind' => 'event', 'vis' => 'followers'],
                ['uid' => $meId, 'title' => 'Lakeside Bonfire Night', 'sub' => 'Munyonyo', 'desc' => 'Carpooling from Bugolobi at 5:30PM for Lake Victoria Tides.', 'loc' => 'Victoria Sunset Deck', 'days' => 2, 'hour' => 18, 'kind' => 'event', 'vis' => 'public'],
                ['uid' => $meId, 'title' => 'Sunday Botanical Brunch', 'sub' => 'Bugolobi', 'desc' => 'Booked the corner garden table for 6 people.', 'loc' => 'The Emerald Yard', 'days' => 6, 'hour' => 13, 'kind' => 'venue', 'vis' => 'followers'],
                ['uid' => $friendIds[0] ?? $meId, 'title' => 'Vinyl Listening & Espresso', 'sub' => 'Kisementi', 'desc' => 'Chill midweek jazz session — drop by anytime after 7PM.', 'loc' => 'Acacia Vinyl & Coffee', 'days' => 3, 'hour' => 19, 'kind' => 'venue', 'vis' => 'public'],
                ['uid' => $friendIds[2] ?? $meId, 'title' => 'Afro-Future Runway Group Arrival', 'sub' => 'Nakasero', 'desc' => 'Red carpet photos at 7PM sharp!', 'loc' => 'Kampala Art Atelier', 'days' => 12, 'hour' => 19, 'kind' => 'event', 'vis' => 'public'],
            ];

            foreach ($planDefs as $i => $pd) {
                $starts = $now->copy()->addDays($pd['days'])->setTime($pd['hour'], 0, 0);
                $planId = (int) DB::table('daily_plans')->insertGetId([
                    'user_id' => $pd['uid'],
                    'title' => $pd['title'],
                    'subtitle' => $pd['sub'],
                    'description' => $pd['desc'],
                    'location' => $pd['loc'],
                    'starts_at' => $starts,
                    'kind' => $pd['kind'],
                    'event_id' => $pd['kind'] === 'event' ? $seededEventIds[$i % count($seededEventIds)] : null,
                    'place_id' => $pd['kind'] === 'venue' ? $placeIds[$i % count($placeIds)] : null,
                    'visibility' => $pd['vis'],
                    'hidden' => 0,
                    'sort_order' => $i,
                    'created_at' => $now->copy()->subDays(1),
                    'updated_at' => $now,
                ]);

                // Invite friends (or invite User #27 to friend's plan)
                if ($pd['uid'] === $meId && count($friendIds) >= 3) {
                    foreach (array_slice($friendIds, 0, 3) as $idx => $fid) {
                        DB::table('daily_plan_invitations')->updateOrInsert(
                            ['daily_plan_id' => $planId, 'user_id' => $fid],
                            ['invited_by' => $meId, 'status' => $idx === 0 ? 'accepted' : 'pending', 'created_at' => $now, 'updated_at' => $now]
                        );
                    }
                } elseif ($pd['uid'] !== $meId) {
                    DB::table('daily_plan_invitations')->updateOrInsert(
                        ['daily_plan_id' => $planId, 'user_id' => $meId],
                        ['invited_by' => $pd['uid'], 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]
                    );
                }
            }
        }

        // ------------------------------------------------------------------
        // 9. Tickets, Purchases, Check-ins, Event Passport Stamps & Achievements
        // ------------------------------------------------------------------
        $myTicketIds = [];
        $ticketEventIndices = [0, 1, 2, 3, 18, 19]; // 3 live today + upcoming + 2 past attended
        foreach ($ticketEventIndices as $idx => $eIdx) {
            if (!isset($seededEventIds[$eIdx])) {
                continue;
            }
            $eid = $seededEventIds[$eIdx];
            $ev = DB::table('events')->where('id', $eid)->first();
            $exists = DB::table('ticket_purchases')->where('user_id', $meId)->where('event_id', $eid)->where('status', 'paid')->first();
            if ($exists) {
                $tRow = DB::table('tickets')->where('ticket_purchase_id', $exists->id)->first();
                if ($tRow) {
                    $myTicketIds[$eid] = (int) $tRow->id;
                }
                continue;
            }
            $tier = $idx % 2 === 0 ? 'vip' : 'regular';
            $price = $tier === 'vip' ? (float) ($ev->vip_price ?? $ev->regular_price ?? 50000) : (float) ($ev->regular_price ?? 40000);
            $ref = 'AKV-PREV-' . $meId . '-' . $eid;
            $tpId = (int) DB::table('ticket_purchases')->insertGetId([
                'user_id' => $meId,
                'event_id' => $eid,
                'ticket_type' => $tier,
                'quantity' => 2,
                'base_total' => $price * 2,
                'service_fee' => $price * 0.05,
                'total_base' => $price * 2.05,
                'base_currency' => 'UGX',
                'total' => $price * 2.05,
                'currency' => 'UGX',
                'payment_method' => 'mobile_money',
                'reference_id' => $ref,
                'status' => 'paid',
                'paid_at' => $now->copy()->subDays(max(1, 10 - $idx)),
                'created_at' => $now->copy()->subDays(max(1, 10 - $idx)),
                'updated_at' => $now,
            ]);
            $code = 'AKV' . strtoupper(substr(md5($ref), 0, 8));
            $tid = (int) DB::table('tickets')->insertGetId([
                'ticket_purchase_id' => $tpId,
                'event_id' => $eid,
                'ticket_code' => $code,
                'ticket_type' => $tier,
                'quantity' => 2,
                'status' => $eIdx >= 18 ? 'used' : 'valid',
                'created_at' => $now->copy()->subDays(max(1, 10 - $idx)),
                'updated_at' => $now,
            ]);
            $myTicketIds[$eid] = $tid;

            // Check-ins for live today (#0) and past attended (#18, #19)
            if (in_array($eIdx, [0, 18, 19], true)) {
                $ciId = (int) DB::table('ticket_check_ins')->insertGetId([
                    'ticket_id' => $tid,
                    'event_id' => $eid,
                    'user_id' => $meId,
                    'scanned_by_user_id' => $meId,
                    'scanned_by_role' => 'organizer',
                    'ticket_code' => $code,
                    'note' => 'Verified express entry',
                    'checked_in_at' => $eIdx === 0 ? $now->copy()->subMinutes(40) : $now->copy()->subDays($eIdx === 18 ? 14 : 7),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                // Event Passport Stamp!
                DB::table('event_passport_stamps')->updateOrInsert(
                    ['user_id' => $meId, 'event_id' => $eid],
                    [
                        'ticket_check_in_id' => $ciId,
                        'stamp_code' => 'STAMP-' . strtoupper(substr(md5($code), 0, 6)),
                        'city' => 'Kampala',
                        'country' => 'Uganda',
                        'vibe_peak_score' => $eIdx === 0 ? 96 : ($eIdx === 18 ? 91 : 88),
                        'rarity' => $eIdx === 0 ? 'legendary' : ($eIdx === 18 ? 'rare' : 'common'),
                        'highlight_media_url' => '/storage/' . ($ev->event_image ?? 'preview/afrobeats_mainstage.jpg'),
                        'issued_at' => $eIdx === 0 ? $now->copy()->subMinutes(35) : $now->copy()->subDays($eIdx === 18 ? 14 : 7),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                );
            }
        }

        // Also give friends paid tickets to Event #0, #1, #2 so "Friends attending" & Event Matching shine!
        foreach (array_slice($friendIds, 0, 6) as $fIdx => $fid) {
            foreach ([0, 1, 2] as $eIdx) {
                $eid = $seededEventIds[$eIdx];
                if (!DB::table('ticket_purchases')->where('user_id', $fid)->where('event_id', $eid)->where('status', 'paid')->exists()) {
                    $tpId = (int) DB::table('ticket_purchases')->insertGetId([
                        'user_id' => $fid,
                        'event_id' => $eid,
                        'ticket_type' => 'regular',
                        'quantity' => 1,
                        'total' => 50000,
                        'currency' => 'UGX',
                        'payment_method' => 'mobile_money',
                        'reference_id' => 'AKV-FR-' . $fid . '-' . $eid,
                        'status' => 'paid',
                        'paid_at' => $now->copy()->subDays(3),
                        'created_at' => $now->copy()->subDays(3),
                        'updated_at' => $now,
                    ]);
                    $code = 'FR' . strtoupper(substr(md5($fid . '-' . $eid), 0, 8));
                    $tid = (int) DB::table('tickets')->insertGetId([
                        'ticket_purchase_id' => $tpId,
                        'event_id' => $eid,
                        'ticket_code' => $code,
                        'ticket_type' => 'regular',
                        'quantity' => 1,
                        'status' => 'valid',
                        'created_at' => $now->copy()->subDays(3),
                        'updated_at' => $now,
                    ]);
                    if ($eIdx === 0) {
                        DB::table('ticket_check_ins')->insert([
                            'ticket_id' => $tid,
                            'event_id' => $eid,
                            'user_id' => $fid,
                            'scanned_by_user_id' => $meId,
                            'scanned_by_role' => 'organizer',
                            'ticket_code' => $code,
                            'checked_in_at' => $now->copy()->subMinutes(20 + $fIdx * 5),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
            }
        }

        // Unlock 5 achievements for User #27 so Profile Passport & Badges look rich
        $achIds = DB::table('achievement_definitions')->orderBy('id')->limit(5)->pluck('id');
        foreach ($achIds as $aIdx => $aid) {
            DB::table('user_achievements')->updateOrInsert(
                ['user_id' => $meId, 'achievement_id' => $aid],
                ['unlocked_at' => $now->copy()->subDays(20 - $aIdx * 3), 'created_at' => $now, 'updated_at' => $now]
            );
        }

        // ------------------------------------------------------------------
        // 10. Event Wish List & Group Chip-In Pools
        // ------------------------------------------------------------------
        if (DB::table('event_wishlist_items')->count() < 8) {
            // User #27's own wishlist items
            $myWishes = [
                [$seededEventIds[3], 'vip', 2, 'Dreaming of celebrating by Lake Victoria with the crew!'],
                [$seededEventIds[7], 'vip', 1, 'Need front-row seats for Afro-Future Runway!'],
                [$seededEventIds[12], 'vvip', 2, 'NYE 2027 countdown goals — let’s make it legendary!'],
            ];
            foreach ($myWishes as $w) {
                DB::table('event_wishlist_items')->updateOrInsert(
                    ['user_id' => $meId, 'event_id' => $w[0]],
                    [
                        'preferred_ticket_type' => $w[1],
                        'desired_quantity' => $w[2],
                        'fulfilled_quantity' => 0,
                        'note' => $w[3],
                        'visibility' => 'public',
                        'status' => 'active',
                        'created_at' => $now->copy()->subDays(4),
                        'updated_at' => $now,
                    ]
                );
            }

            // Friends' wish lists + Group Chip-In Pools so User #27 can gift or chip in!
            foreach (array_slice($friendIds, 0, 5) as $fIdx => $fid) {
                $eid = $seededEventIds[($fIdx + 3) % count($seededEventIds)];
                $wid = (int) DB::table('event_wishlist_items')->insertGetId([
                    'user_id' => $fid,
                    'event_id' => $eid,
                    'preferred_ticket_type' => $fIdx % 2 === 0 ? 'vip' : 'regular',
                    'desired_quantity' => 1,
                    'fulfilled_quantity' => 0,
                    'note' => 'Birthday weekend wish — would love to pull up with everyone!',
                    'visibility' => 'public',
                    'status' => 'active',
                    'created_at' => $now->copy()->subDays(3 - min(2, $fIdx)),
                    'updated_at' => $now,
                ]);

                if ($fIdx < 3) {
                    $targetAmt = 120000;
                    $raisedAmt = 45000 + $fIdx * 20000;
                    $poolId = (int) DB::table('wishlist_gift_pools')->insertGetId([
                        'wishlist_item_id' => $wid,
                        'recipient_user_id' => $fid,
                        'event_id' => $eid,
                        'ticket_tier' => 'vip',
                        'target_amount' => $targetAmt,
                        'raised_amount' => $raisedAmt,
                        'currency' => 'UGX',
                        'occasion_label' => ['Birthday Surprise', 'Graduation Turn-Up', 'Squad Weekend'][$fIdx],
                        'status' => 'open',
                        'created_at' => $now->copy()->subDays(2),
                        'updated_at' => $now,
                    ]);
                    DB::table('wishlist_pool_contributions')->insert([
                        'pool_id' => $poolId,
                        'contributor_user_id' => $friendIds[($fIdx + 4) % count($friendIds)],
                        'amount' => $raisedAmt,
                        'tokens_used' => 0,
                        'message' => 'Let’s get you through the VIP gates!',
                        'is_anonymous' => 0,
                        'payment_reference' => 'POOL-' . $poolId . '-INIT',
                        'status' => 'paid',
                        'created_at' => $now->copy()->subDay(),
                        'updated_at' => $now,
                    ]);
                }
            }
        }

        // ------------------------------------------------------------------
        // 11. Akavaako PULSE (Live settings, Moments, Streams, Crowd Prompts)
        // ------------------------------------------------------------------
        foreach ([0, 1, 2] as $eIdx) {
            $eid = $seededEventIds[$eIdx];
            DB::table('event_pulse_settings')->updateOrInsert(
                ['event_id' => $eid],
                [
                    'is_enabled' => 1,
                    'status_override' => 'live',
                    'live_starts_at' => $now->copy()->subHours(2),
                    'live_ends_at' => $now->copy()->addHours(10),
                    'broadcast_policy' => 'everyone',
                    'moment_upload_policy' => 'everyone',
                    'viewing_policy' => 'public',
                    'max_concurrent_streams' => 10,
                    'allow_replays' => 1,
                    'archive_moments_visible' => 1,
                    'require_age_confirmation' => 0,
                    'created_at' => $now->copy()->subDay(),
                    'updated_at' => $now,
                ]
            );

            if (DB::table('pulse_moments')->where('event_id', $eid)->count() === 0) {
                $momentNotes = [
                    'Crowd went electric the second the brass section walked on stage!',
                    'Lights, smoke, and pure Kampala energy right here in VIP.',
                    'Sunset hitting the terrace while the opening DJ drops Afro-house gems.',
                    'Best dressed crew in the entire venue tonight!',
                    'Hands in the air — you HAVE to be here right now!',
                ];
                for ($m = 0; $m < 5; $m++) {
                    $author = $m === 0 ? $meId : $friendIds[($eIdx + $m) % count($friendIds)];
                    $img = $assets['portraits'][($eIdx * 3 + $m) % count($assets['portraits'])];
                    $pmId = (int) DB::table('pulse_moments')->insertGetId([
                        'uuid' => (string) Str::uuid(),
                        'event_id' => $eid,
                        'user_id' => $author,
                        'media_type' => 'image',
                        'media_path' => $img,
                        'thumbnail_path' => $img,
                        'mime_type' => 'image/jpeg',
                        'file_size' => 145000,
                        'width' => 900,
                        'height' => 1200,
                        'caption' => $momentNotes[$m],
                        'is_sensitive' => 0,
                        'moderation_status' => 'approved',
                        'likes_count' => rand(18, 145),
                        'reactions_count' => rand(10, 60),
                        'comments_count' => 2,
                        'shares_count' => rand(3, 22),
                        'views_count' => rand(90, 640),
                        'created_at' => $now->copy()->subMinutes(($m + 1) * 14),
                        'updated_at' => $now,
                    ]);
                    DB::table('pulse_moment_comments')->insert([
                        ['moment_id' => $pmId, 'user_id' => $friendIds[($m + 1) % count($friendIds)], 'body' => 'Looks insane! Pulling up in 10 mins!', 'moderation_status' => 'approved', 'created_at' => $now->copy()->subMinutes(8), 'updated_at' => $now],
                        ['moment_id' => $pmId, 'user_id' => $friendIds[($m + 2) % count($friendIds)], 'body' => 'Save me a spot near the front!', 'moderation_status' => 'approved', 'created_at' => $now->copy()->subMinutes(3), 'updated_at' => $now],
                    ]);
                }
            }

            if (DB::table('pulse_streams')->where('event_id', $eid)->count() === 0) {
                $thumb1 = '/storage/' . $assets['portraits'][$eIdx % count($assets['portraits'])];
                $thumb2 = '/storage/' . $assets['portraits'][($eIdx + 4) % count($assets['portraits'])];
                DB::table('pulse_streams')->insert([
                    [
                        'uuid' => (string) Str::uuid(),
                        'event_id' => $eid,
                        'user_id' => $friendIds[$eIdx % count($friendIds)],
                        'title' => 'Front Row Mainstage Live Cam',
                        'description' => 'Live audio & stage lighting straight from the center crowd!',
                        'status' => 'active',
                        'provider' => 'livekit',
                        'provider_room_name' => 'pulse_live_' . $eid . '_1',
                        'thumbnail_url' => $thumb1,
                        'allow_replay' => 1,
                        'is_sensitive' => 0,
                        'moderation_status' => 'approved',
                        'viewer_count' => rand(42, 188),
                        'peak_viewer_count' => rand(190, 320),
                        'reactions_count' => rand(120, 480),
                        'comments_count' => 14,
                        'shares_count' => 19,
                        'started_at' => $now->copy()->subMinutes(35),
                        'ended_at' => null,
                        'last_heartbeat_at' => $now,
                        'created_at' => $now->copy()->subMinutes(35),
                        'updated_at' => $now,
                    ],
                    [
                        'uuid' => (string) Str::uuid(),
                        'event_id' => $eid,
                        'user_id' => $friendIds[($eIdx + 2) % count($friendIds)],
                        'title' => 'DJ Booth & Sunset Deck POV',
                        'description' => 'Behind the decks with the guest selectors!',
                        'status' => 'ended',
                        'provider' => 'livekit',
                        'provider_room_name' => 'pulse_replay_' . $eid . '_2',
                        'thumbnail_url' => $thumb2,
                        'allow_replay' => 1,
                        'is_sensitive' => 0,
                        'moderation_status' => 'approved',
                        'viewer_count' => 0,
                        'peak_viewer_count' => 142,
                        'reactions_count' => 95,
                        'comments_count' => 9,
                        'shares_count' => 11,
                        'started_at' => $now->copy()->subHours(2),
                        'ended_at' => $now->copy()->subHour(),
                        'last_heartbeat_at' => $now->copy()->subHour(),
                        'created_at' => $now->copy()->subHours(2),
                        'updated_at' => $now,
                    ],
                ]);
            }

            if (DB::table('event_crowd_prompts')->where('event_id', $eid)->count() === 0) {
                DB::table('event_crowd_prompts')->insert([
                    ['event_id' => $eid, 'user_id' => $friendIds[0] ?? $meId, 'prompt_type' => 'vibe_check', 'body' => 'Main stage energy right now — 10/10! Who else is by the left speaker tower?', 'zone_label' => 'Main Stage', 'is_verified_attendee' => 1, 'fire_count' => 34, 'ice_count' => 1, 'expires_at' => $now->copy()->addHours(12), 'created_at' => $now->copy()->subMinutes(12), 'updated_at' => $now],
                    ['event_id' => $eid, 'user_id' => $friendIds[1] ?? $meId, 'prompt_type' => 'dj_shoutout', 'body' => 'Drop an Amapiano remix next! The whole VIP lounge is ready!', 'zone_label' => 'VIP Deck', 'is_verified_attendee' => 1, 'fire_count' => 22, 'ice_count' => 0, 'expires_at' => $now->copy()->addHours(12), 'created_at' => $now->copy()->subMinutes(6), 'updated_at' => $now],
                ]);
            }
        }

        // ------------------------------------------------------------------
        // 12. Vibe Map Heat Snapshots, Flash Drops & 24h Move Polls
        // ------------------------------------------------------------------
        if (DB::table('vibe_heat_snapshots')->count() === 0) {
            foreach (array_slice($seededEventIds, 0, 8) as $i => $eid) {
                $ev = DB::table('events')->where('id', $eid)->first();
                $score = $i < 3 ? rand(86, 98) : rand(58, 84);
                DB::table('vibe_heat_snapshots')->insert([
                    'entity_type' => 'event',
                    'entity_id' => $eid,
                    'latitude' => $ev->latitude ?? 0.3285,
                    'longitude' => $ev->longitude ?? 32.5931,
                    'city' => 'Kampala',
                    'country' => 'Uganda',
                    'geohash' => $ev->geohash ?? 's8p000',
                    'vibe_score' => $score,
                    'tier' => $score >= 85 ? 'electric' : ($score >= 70 ? 'hot' : 'warming'),
                    'trend_velocity' => $i < 3 ? 'surging' : 'rising',
                    'active_streams_count' => $i < 3 ? 2 : 0,
                    'recent_moments_count' => rand(5, 24),
                    'recent_checkins_count' => rand(12, 95),
                    'recent_sales_count' => rand(18, 120),
                    'presence_count' => rand(30, 240),
                    'computed_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            foreach (array_slice($placeIds, 0, 5) as $i => $pid) {
                $pl = DB::table('places')->where('id', $pid)->first();
                DB::table('vibe_heat_snapshots')->insert([
                    'entity_type' => 'place',
                    'entity_id' => $pid,
                    'latitude' => $pl->latitude ?? 0.3292,
                    'longitude' => $pl->longitude ?? 32.5964,
                    'city' => 'Kampala',
                    'country' => 'Uganda',
                    'geohash' => 's8p0pl' . $i,
                    'vibe_score' => rand(72, 92),
                    'tier' => $i < 2 ? 'electric' : 'hot',
                    'trend_velocity' => 'rising',
                    'active_streams_count' => 0,
                    'recent_moments_count' => rand(4, 15),
                    'recent_checkins_count' => rand(10, 45),
                    'recent_sales_count' => 0,
                    'presence_count' => rand(22, 110),
                    'computed_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        if (DB::table('vibe_flash_drops')->count() === 0) {
            $drops = [
                [$seededEventIds[0], $organizerIds[0], '30% Off Express Gate Entry (Next 25)', 'discount', 30, 25, 9],
                [$seededEventIds[1], $organizerIds[2], 'Free Sunset Welcome Cocktail on Arrival', 'free_drink', 0, 40, 14],
                [$seededEventIds[2], $organizerIds[1], '2-for-1 VIP Boiler Room Upgrade', 'vip_upgrade', 50, 15, 6],
            ];
            foreach ($drops as $d) {
                DB::table('vibe_flash_drops')->insert([
                    'event_id' => $d[0],
                    'organizer_id' => $d[1],
                    'title' => $d[2],
                    'perk_type' => $d[3],
                    'discount_percent' => $d[4],
                    'max_claims' => $d[5],
                    'claims_count' => $d[6],
                    'radius_km' => 15.0,
                    'status' => 'active',
                    'starts_at' => $now->copy()->subMinutes(20),
                    'expires_at' => $now->copy()->addDays(2),
                    'created_at' => $now->copy()->subMinutes(20),
                    'updated_at' => $now,
                ]);
            }
        }

        if (DB::table('vibe_polls')->count() === 0) {
            $polls = [
                ['uid' => $friendIds[0] ?? $meId, 'q' => 'Where is everyone pulling up tonight?', 'opts' => [['Kampala Afrobeats Mainstage', $seededEventIds[0], 24], ['Golden Hour Rooftop Grooves', $seededEventIds[1], 19], ['Amapiano Boiler Warehouse', $seededEventIds[2], 15]]],
                ['uid' => $friendIds[2] ?? $meId, 'q' => 'Sunday recovery plan with the squad?', 'opts' => [['Botanical Brunch & Live Band', $seededEventIds[5], 31], ['Lake Victoria Bonfire & Tides', $seededEventIds[3], 22]]],
            ];
            foreach ($polls as $p) {
                $pollId = (int) DB::table('vibe_polls')->insertGetId([
                    'user_id' => $p['uid'],
                    'question' => $p['q'],
                    'poll_type' => 'weekend_move',
                    'city' => 'Kampala',
                    'status' => 'active',
                    'expires_at' => $now->copy()->addDays(2),
                    'created_at' => $now->copy()->subHours(2),
                    'updated_at' => $now,
                ]);
                foreach ($p['opts'] as $opt) {
                    DB::table('vibe_poll_options')->insert([
                        'poll_id' => $pollId,
                        'event_id' => $opt[1],
                        'label' => $opt[0],
                        'votes_count' => $opt[2],
                        'created_at' => $now->copy()->subHours(2),
                        'updated_at' => $now,
                    ]);
                }
            }
        }

        // ------------------------------------------------------------------
        // 13. Viral Marketing: Campaigns, Hype Challenges, Squad Drops, Media Kit & Promoter Wallet
        // ------------------------------------------------------------------
        foreach (array_slice($seededEventIds, 0, 4) as $i => $eid) {
            DB::table('event_marketing_campaigns')->updateOrInsert(
                ['event_id' => $eid],
                [
                    'is_enabled' => 1,
                    'commission_percent' => 10.00,
                    'commission_fixed_ugx' => 0,
                    'token_bonus_per_sale' => 250,
                    'milestone_sales_target' => 5,
                    'milestone_reward_type' => 'free_vip_ticket',
                    'max_promoter_budget_ugx' => 2500000,
                    'total_commission_spent_ugx' => 185000,
                    'clearing_policy' => 'post_event',
                    'created_at' => $now->copy()->subDays(10),
                    'updated_at' => $now,
                ]
            );

            if (DB::table('event_hype_challenges')->where('event_id', $eid)->count() === 0) {
                $chId = (int) DB::table('event_hype_challenges')->insertGetId([
                    'event_id' => $eid,
                    'created_by_user_id' => $meId,
                    'title' => ['Best Festival Fit Check', 'Golden Hour Toast Reel', 'Amapiano Footwork Challenge', 'Sunset Squad Energy'][$i],
                    'description' => 'Drop a Trend tagged to this event and rally likes — top creator wins VIP passes + cash & tokens!',
                    'hashtag' => ['#KampalaFitCheck', '#SkylineToast', '#Boiler256Dance', '#LakeVibesCrew'][$i],
                    'prize_summary' => '2x Free VIP Passes + 2,500 Tokens + UGX 100K',
                    'reward_tokens' => 2500,
                    'reward_cash_ugx' => 100000,
                    'free_ticket_tier' => 'vip',
                    'starts_at' => $now->copy()->subDays(5),
                    'ends_at' => $now->copy()->addDays(21),
                    'status' => 'active',
                    'created_at' => $now->copy()->subDays(5),
                    'updated_at' => $now,
                ]);
                if (!empty($seededTrendIds)) {
                    DB::table('event_challenge_entries')->insert([
                        'challenge_id' => $chId,
                        'user_id' => $friendIds[$i % count($friendIds)],
                        'trend_id' => $seededTrendIds[$i % count($seededTrendIds)],
                        'is_winner' => 0,
                        'created_at' => $now->copy()->subDays(2),
                        'updated_at' => $now,
                    ]);
                }
            }

            if (DB::table('event_squad_drops')->where('event_id', $eid)->count() === 0) {
                $paidCount = $i === 0 ? 3 : 2;
                $sqId = (int) DB::table('event_squad_drops')->insertGetId([
                    'code' => 'SQD' . strtoupper(substr(md5('sqd-' . $eid), 0, 5)),
                    'event_id' => $eid,
                    'leader_user_id' => $i === 0 ? $meId : $friendIds[$i % count($friendIds)],
                    'name' => ['Kampala Day Ones', 'Kololo Sunset Crew', 'Boiler Room VVIPs', 'Lake Vibes Squad'][$i],
                    'visibility' => 'open_crew',
                    'target_size' => 4,
                    'current_paid_count' => $paidCount,
                    'perk_type' => 'tokens_cashback',
                    'perk_tokens_per_member' => 1500,
                    'status' => 'open',
                    'expires_at' => $now->copy()->addDays(10),
                    'created_at' => $now->copy()->subDays(2),
                    'updated_at' => $now,
                ]);
                foreach (array_slice(array_merge([$meId], $friendIds), 0, $paidCount + 1) as $sIdx => $uid) {
                    $isPaidMember = $sIdx < $paidCount;
                    DB::table('event_squad_members')->updateOrInsert(
                        ['squad_drop_id' => $sqId, 'user_id' => $uid],
                        ['status' => $isPaidMember ? 'paid' : 'joined', 'joined_at' => $now->copy()->subDay(), 'paid_at' => $isPaidMember ? $now->copy()->subDay() : null, 'created_at' => $now, 'updated_at' => $now]
                    );
                }
            }

            if (DB::table('event_media_kit_assets')->where('event_id', $eid)->count() === 0) {
                $ev = DB::table('events')->where('id', $eid)->first();
                DB::table('event_media_kit_assets')->insert([
                    'event_id' => $eid,
                    'uploaded_by_user_id' => $meId,
                    'title' => 'Official Vertical Story Poster',
                    'asset_type' => 'poster',
                    'file_path' => $ev->event_image ?? 'preview/afrobeats_mainstage.jpg',
                    'mime_type' => 'image/jpeg',
                    'file_size' => 185000,
                    'downloads_count' => rand(14, 68),
                    'created_at' => $now->copy()->subDays(3),
                    'updated_at' => $now,
                ]);
            }
        }

        // Promoter Wallet Ledger for User #27
        if (DB::table('promoter_wallet_ledger')->where('user_id', $meId)->count() === 0) {
            DB::table('promoter_wallet_ledger')->insert([
                ['user_id' => $meId, 'type' => 'commission_earned', 'amount' => 65000, 'balance_after' => 65000, 'pending_after' => 0, 'reason' => 'Commission from 5 tickets sold via Trend · Kampala Afrobeats', 'idempotency_key' => 'prev_prom_1', 'created_at' => $now->copy()->subDays(12), 'updated_at' => $now],
                ['user_id' => $meId, 'type' => 'commission_earned', 'amount' => 70000, 'balance_after' => 135000, 'pending_after' => 0, 'reason' => 'Commission from Squad Drop referral · Golden Hour Rooftop', 'idempotency_key' => 'prev_prom_2', 'created_at' => $now->copy()->subDays(6), 'updated_at' => $now],
                ['user_id' => $meId, 'type' => 'bonus', 'amount' => 50000, 'balance_after' => 185000, 'pending_after' => 45000, 'reason' => 'Top Tastemaker Milestone Bonus unlocked', 'idempotency_key' => 'prev_prom_3', 'created_at' => $now->copy()->subDays(2), 'updated_at' => $now],
            ]);
        }

        // ------------------------------------------------------------------
        // 14. Event Matching (Availabilities, Matching Groups & Active Match)
        // ------------------------------------------------------------------
        $matchEventId = $seededEventIds[0];
        foreach (array_merge([$meId], array_slice($friendIds, 0, 6)) as $mIdx => $uid) {
            DB::table('match_availabilities')->updateOrInsert(
                ['event_id' => $matchEventId, 'user_id' => $uid],
                [
                    'party_type' => $mIdx % 3 === 0 ? 'group' : 'solo',
                    'note' => ['Front row Afrobeats energy — say hi!', 'Looking for a fun sunset cocktail crew', 'Down for VIP dancing & good vibes', 'Here for the live band & late-night DJ set'][$mIdx % 4],
                    'gender_preference' => 'any',
                    'attendance_verified_at' => $now->copy()->subMinutes(45),
                    'interests' => json_encode(['Afrobeats', 'Rooftops', 'Live Music', 'Photography']),
                    'media_path' => $assets['portraits'][$mIdx % count($assets['portraits'])],
                    'media_type' => 'image',
                    'media_captured_at' => $now->copy()->subMinutes(40),
                    'media_expires_at' => $now->copy()->addDays(2),
                    'onboarding_completed_at' => $now->copy()->subMinutes(38),
                    'status' => 'available',
                    'expires_at' => $now->copy()->addDays(2),
                    'created_at' => $now->copy()->subMinutes(45),
                    'updated_at' => $now,
                ]
            );
        }

        if (DB::table('matching_groups')->count() === 0) {
            $mgId = (int) DB::table('matching_groups')->insertGetId([
                'event_id' => $matchEventId,
                'created_by' => $meId,
                'name' => 'Kololo VIP Dance Crew',
                'note' => 'High-energy crew by the main stage — everyone welcome!',
                'max_members' => 6,
                'status' => 'open',
                'expires_at' => $now->copy()->addDays(2),
                'created_at' => $now->copy()->subHours(2),
                'updated_at' => $now,
            ]);
            foreach ([$meId, $friendIds[0] ?? $meId, $friendIds[1] ?? $meId] as $idx => $uid) {
                DB::table('matching_group_members')->updateOrInsert(
                    ['matching_group_id' => $mgId, 'user_id' => $uid],
                    ['role' => $idx === 0 ? 'owner' : 'member', 'status' => 'accepted', 'consented_at' => $now->copy()->subHour(), 'joined_at' => $now->copy()->subHour(), 'created_at' => $now, 'updated_at' => $now]
                );
            }
        }

        if (DB::table('event_matches')->where('requester_id', $meId)->orWhere('recipient_id', $meId)->count() === 0 && isset($friendIds[2])) {
            $matchConvId = (int) DB::table('conversations')->insertGetId([
                'is_group' => 0,
                'name' => null,
                'event_id' => $matchEventId,
                'created_at' => $now->copy()->subMinutes(30),
                'updated_at' => $now,
            ]);
            $emId = (int) DB::table('event_matches')->insertGetId([
                'event_id' => $matchEventId,
                'kind' => 'solo',
                'requester_id' => $meId,
                'recipient_id' => $friendIds[2],
                'conversation_id' => $matchConvId,
                'status' => 'confirmed',
                'confirmed_at' => $now->copy()->subMinutes(25),
                'expires_at' => $now->copy()->addDays(2),
                'meeting_point_name' => 'Orange VIP Arch — Main Stage Left',
                'meeting_point_latitude' => 0.3286,
                'meeting_point_longitude' => 32.5933,
                'created_at' => $now->copy()->subMinutes(30),
                'updated_at' => $now,
            ]);
            DB::table('conversations')->where('id', $matchConvId)->update(['match_id' => $emId]);
            foreach ([$meId, $friendIds[2]] as $uid) {
                DB::table('conversation_participants')->updateOrInsert(
                    ['conversation_id' => $matchConvId, 'user_id' => $uid],
                    ['role' => 'member', 'joined_at' => $now->copy()->subMinutes(30), 'created_at' => $now, 'updated_at' => $now]
                );
            }
            DB::table('messages')->insert([
                ['conversation_id' => $matchConvId, 'sender_id' => $friendIds[2], 'body' => 'Hey! Saw we matched at Afrobeats Mainstage — I’m near the VIP terrace bar!', 'type' => 'text', 'created_at' => $now->copy()->subMinutes(20), 'updated_at' => $now],
                ['conversation_id' => $matchConvId, 'sender_id' => $meId, 'body' => 'Awesome! Heading over to the orange VIP arch in 5 mins.', 'type' => 'text', 'created_at' => $now->copy()->subMinutes(15), 'updated_at' => $now],
            ]);
        }

        // ------------------------------------------------------------------
        // 15. Event Communities, Conversations, Reward Rules & Notifications
        // ------------------------------------------------------------------
        foreach ([0, 1, 2] as $eIdx) {
            $eid = $seededEventIds[$eIdx];
            if (!DB::table('event_communities')->where('event_id', $eid)->exists()) {
                $ev = DB::table('events')->where('id', $eid)->first();
                $convId = (int) DB::table('conversations')->insertGetId([
                    'is_group' => 1,
                    'name' => $ev->event_name . ' Community',
                    'event_id' => $eid,
                    'created_at' => $now->copy()->subDays(4),
                    'updated_at' => $now,
                ]);
                DB::table('event_communities')->insert([
                    'event_id' => $eid,
                    'conversation_id' => $convId,
                    'is_enabled' => 1,
                    'open_at' => $now->copy()->subDays(4),
                    'close_at' => $now->copy()->addDays(14),
                    'announcement_only' => 0,
                    'created_by' => $meId,
                    'created_at' => $now->copy()->subDays(4),
                    'updated_at' => $now,
                ]);
                foreach (array_merge([$meId], array_slice($friendIds, 0, 5)) as $idx => $uid) {
                    DB::table('conversation_participants')->updateOrInsert(
                        ['conversation_id' => $convId, 'user_id' => $uid],
                        ['role' => $idx === 0 ? 'admin' : 'member', 'joined_at' => $now->copy()->subDays(3), 'created_at' => $now, 'updated_at' => $now]
                    );
                }
                DB::table('messages')->insert([
                    ['conversation_id' => $convId, 'sender_id' => $friendIds[0] ?? $meId, 'body' => 'Welcome everyone! Doors open at 4PM — drop your ETA below so we link up!', 'type' => 'text', 'created_at' => $now->copy()->subHours(3), 'updated_at' => $now],
                    ['conversation_id' => $convId, 'sender_id' => $friendIds[1] ?? $meId, 'body' => 'Pulling up from Kololo with 4 friends around 6:30PM!', 'type' => 'text', 'created_at' => $now->copy()->subHours(1), 'updated_at' => $now],
                ]);
            }
        }

        // Fresh direct conversations for User #27
        foreach (array_slice($friendIds, 0, 3) as $cIdx => $fid) {
            $existingConv = DB::table('conversations as c')
                ->join('conversation_participants as p1', 'p1.conversation_id', '=', 'c.id')
                ->join('conversation_participants as p2', 'p2.conversation_id', '=', 'c.id')
                ->where('c.is_group', 0)
                ->whereNull('c.match_id')
                ->where('p1.user_id', $meId)
                ->where('p2.user_id', $fid)
                ->select('c.id')
                ->first();
            if (!$existingConv) {
                $cid = (int) DB::table('conversations')->insertGetId([
                    'is_group' => 0,
                    'created_at' => $now->copy()->subHours(5 - $cIdx),
                    'updated_at' => $now,
                ]);
                DB::table('conversation_participants')->insert([
                    ['conversation_id' => $cid, 'user_id' => $meId, 'role' => 'member', 'joined_at' => $now->copy()->subHours(5), 'created_at' => $now, 'updated_at' => $now],
                    ['conversation_id' => $cid, 'user_id' => $fid, 'role' => 'member', 'joined_at' => $now->copy()->subHours(5), 'created_at' => $now, 'updated_at' => $now],
                ]);
                $chatLines = [
                    'Are we still meeting at Skyline Terrace before the main set tonight?',
                    'Just saw your latest Trend — the lighting shot was fire!',
                    'Sent you an invite for Sunday Botanical Brunch — check your Plans tab!',
                ];
                DB::table('messages')->insert([
                    'conversation_id' => $cid,
                    'sender_id' => $fid,
                    'body' => $chatLines[$cIdx],
                    'type' => 'text',
                    'created_at' => $now->copy()->subMinutes(10 + $cIdx * 12),
                    'updated_at' => $now,
                ]);
            }
        }

        // Reward Rules & Ledger
        if (DB::table('reward_rules')->count() === 0) {
            DB::table('reward_rules')->insert([
                ['key' => 'buy_ticket', 'name' => 'Purchase an Event Ticket', 'category' => 'tickets', 'tokens' => 150, 'reputation' => 15, 'condition_type' => 'event_purchase', 'is_repeatable' => 1, 'is_active' => 1, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
                ['key' => 'publish_trend', 'name' => 'Post a Trend with Event Tag', 'category' => 'social', 'tokens' => 75, 'reputation' => 10, 'condition_type' => 'trend_created', 'is_repeatable' => 1, 'is_active' => 1, 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now],
                ['key' => 'gift_wishlist', 'name' => 'Surprise a Friend from Wish List', 'category' => 'gifting', 'tokens' => 300, 'reputation' => 30, 'condition_type' => 'wishlist_gift', 'is_repeatable' => 1, 'is_active' => 1, 'sort_order' => 3, 'created_at' => $now, 'updated_at' => $now],
                ['key' => 'squad_drop_unlocked', 'name' => 'Squad Ticket Drop unlocked', 'category' => 'marketing', 'tokens' => 1500, 'reputation' => 35, 'condition_type' => 'squad_drop', 'is_repeatable' => 1, 'is_active' => 1, 'sort_order' => 4, 'created_at' => $now, 'updated_at' => $now],
            ]);
        }

        // Rich Notifications for User #27
        if (DB::table('notifications')->where('user_id', $meId)->where('created_at', '>=', $now->copy()->subDays(2))->count() < 5) {
            $notifs = [
                ['actor' => $friendIds[0] ?? $meId, 'title' => 'New Trend Like', 'msg' => 'Tendo Phillip loved your Kampala Afrobeats Trend.', 'type' => 'like', 'kind' => 'trend_like', 'data' => ['event_id' => $seededEventIds[0]]],
                ['actor' => $friendIds[2] ?? $meId, 'title' => 'It’s an Event Match!', 'msg' => 'Esther Nakimera matched with you at Kampala Afrobeats Mainstage.', 'type' => 'match', 'kind' => 'match_confirmed', 'data' => ['event_id' => $seededEventIds[0]]],
                ['actor' => $friendIds[1] ?? $meId, 'title' => 'Plan Invite', 'msg' => 'Moses King invited you to Vinyl Listening & Espresso.', 'type' => 'plan', 'kind' => 'plan_invite', 'data' => ['event_id' => $seededEventIds[6]]],
                ['actor' => $friendIds[3] ?? $meId, 'title' => 'LIVE on Akavaako PULSE', 'msg' => 'Daisy Nakazzi went live from Golden Hour Rooftop Grooves!', 'type' => 'pulse', 'kind' => 'pulse_live', 'data' => ['event_id' => $seededEventIds[1]]],
                ['actor' => $friendIds[4] ?? $meId, 'title' => 'Squad Drop Almost Unlocked', 'msg' => '3/4 friends paid in Kampala Day Ones — 1 more ticket unlocks +1,500 tokens!', 'type' => 'squad', 'kind' => 'squad_progress', 'data' => ['event_id' => $seededEventIds[0]]],
            ];
            foreach ($notifs as $i => $nf) {
                DB::table('notifications')->insert([
                    'user_id' => $meId,
                    'actor_id' => $nf['actor'],
                    'title' => $nf['title'],
                    'message' => $nf['msg'],
                    'type' => $nf['type'],
                    'kind' => $nf['kind'],
                    'data' => json_encode($nf['data']),
                    'created_at' => $now->copy()->subMinutes(($i + 1) * 18),
                    'updated_at' => $now,
                ]);
            }
        }

        $this->command?->info('PreviewShowcaseSeeder completed successfully!');
    }
}
