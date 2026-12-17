<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\PulseMoment;
use App\Models\PulseStream;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VibeHeatMapTest extends TestCase
{
    use RefreshDatabase;

    public function test_vibe_heatmap_scores_live_activity_and_recommends_escape_from_dull_spot(): void
    {
        $orgUser = User::factory()->create();
        $organizer = Organizer::create([
            'user_id' => $orgUser->id,
            'business_name' => 'Kampala Pulse Events',
            'business_email' => 'pulse@akavaako.test',
        ]);

        // Dull event right next to the user (Ntinda)
        $dullEvent = Event::create([
            'event_name' => 'Quiet Lounge Mixer',
            'category' => 'Nightlife',
            'organizer_id' => $organizer->id,
            'location' => 'Ntinda, Kampala',
            'venue' => 'Ntinda Courtyard',
            'latitude' => 0.3544,
            'longitude' => 32.6126,
            'city' => 'Kampala',
            'event_date' => now()->toDateString(),
            'start_time' => now()->subHour()->format('H:i:s'),
            'end_time' => now()->addHours(4)->format('H:i:s'),
            'regular_price' => 20000,
            'regular_quantity' => 200,
        ]);

        // Massive buzzing event 3.5 km away (Kololo Airstrip)
        $hotEvent = Event::create([
            'event_name' => 'Kololo Afro-House Rave',
            'category' => 'Music',
            'organizer_id' => $organizer->id,
            'location' => 'Kololo, Kampala',
            'venue' => 'Kololo Airstrip',
            'latitude' => 0.3282,
            'longitude' => 32.5931,
            'city' => 'Kampala',
            'event_date' => now()->toDateString(),
            'start_time' => now()->subHour()->format('H:i:s'),
            'end_time' => now()->addHours(5)->format('H:i:s'),
            'regular_price' => 50000,
            'regular_quantity' => 500,
        ]);

        // Add live PULSE streams, moments, door check-ins, and recent sales to $hotEvent
        $fans = User::factory()->count(6)->create();
        foreach ($fans->take(2) as $i => $fan) {
            PulseStream::create([
                'uuid' => (string) Str::uuid(),
                'event_id' => $hotEvent->id,
                'user_id' => $fan->id,
                'title' => "Live Set #{$i}",
                'status' => PulseStream::STATUS_ACTIVE,
                'provider' => 'livekit',
                'provider_room_name' => 'room-hot-'.$i.'-'.Str::random(6),
                'viewer_count' => 25,
                'started_at' => now()->subMinutes(15),
                'last_heartbeat_at' => now(),
            ]);
        }

        foreach ($fans as $i => $fan) {
            PulseMoment::create([
                'uuid' => (string) Str::uuid(),
                'event_id' => $hotEvent->id,
                'user_id' => $fan->id,
                'media_type' => 'image',
                'media_path' => "pulse/moment-{$i}.jpg",
                'mime_type' => 'image/jpeg',
                'moderation_status' => 'approved',
                'caption' => 'Kololo is packed!',
            ]);

            $purchase = TicketPurchase::create([
                'user_id' => $fan->id,
                'event_id' => $hotEvent->id,
                'ticket_type' => 'regular',
                'quantity' => 2,
                'base_total' => 100000,
                'service_fee' => 5000,
                'total' => 105000,
                'currency' => 'UGX',
                'status' => 'paid',
                'paid_at' => now()->subMinutes(10),
            ]);

            $ticket = Ticket::create([
                'ticket_purchase_id' => $purchase->id,
                'event_id' => $hotEvent->id,
                'ticket_code' => 'TKT'.strtoupper(Str::random(8)),
                'ticket_type' => 'regular',
                'quantity' => 1,
            ]);

            TicketCheckIn::create([
                'event_id' => $hotEvent->id,
                'user_id' => $fan->id,
                'ticket_id' => $ticket->id,
                'scanned_by_user_id' => $orgUser->id,
                'scanned_by_role' => 'owner',
                'ticket_code' => $ticket->ticket_code,
                'checked_in_at' => now()->subMinutes(12),
            ]);
        }

        // User is standing at the dull Ntinda event and checks the Vibe Heat Map
        $viewer = User::factory()->create();
        Sanctum::actingAs($viewer);

        // Opt-in anonymized presence ping
        $this->postJson('/api/v1/map/presence', [
            'lat' => 0.3544,
            'lng' => 32.6126,
        ])->assertOk()->assertJsonPath('data.city', 'Kampala');

        $res = $this->getJson('/api/v1/map/heatmap?lat=0.3544&lng=32.6126&radius_km=25')
            ->assertOk();

        $hotspots = $res->json('data.hotspots');
        $this->assertGreaterThanOrEqual(2, count($hotspots));
        // Top-ranked hotspot must be Kololo Afro-House Rave with "on_fire" tier!
        $this->assertEquals($hotEvent->id, $hotspots[0]['entity_id']);
        $this->assertEquals('on_fire', $hotspots[0]['tier']);
        $this->assertGreaterThanOrEqual(75, $hotspots[0]['vibe_score']);

        // Local area is quiet -> Escape suggestion recommends Kololo Afro-House Rave!
        $this->assertTrue($res->json('data.local_status.is_dull'));
        $this->assertNotEmpty($res->json('data.escape_suggestions'));
        $this->assertEquals($hotEvent->id, $res->json('data.escape_suggestions.0.entity_id'));

        // National regions summary shows Kampala active
        $regions = $this->getJson('/api/v1/map/regions')->assertOk()->json('data.regions');
        $kampala = collect($regions)->firstWhere('name', 'Kampala');
        $this->assertNotNull($kampala);
        $this->assertGreaterThanOrEqual(75, $kampala['peak_vibe_score']);
        $this->assertEquals(2, $kampala['active_streams']);
    }

    public function test_worldwide_events_in_london_and_international_payout_channels_work_globally(): void
    {
        $orgUser = User::factory()->create();
        $organizer = Organizer::create([
            'user_id' => $orgUser->id,
            'business_name' => 'Global Stage Collective',
            'business_email' => 'global@akavaako.test',
        ]);

        // Live event in London, United Kingdom
        $londonEvent = Event::create([
            'event_name' => 'Shoreditch Rooftop Sessions',
            'category' => 'Music',
            'organizer_id' => $organizer->id,
            'location' => 'Shoreditch, London, UK',
            'venue' => 'East London Loft',
            'latitude' => 51.5255,
            'longitude' => -0.0785,
            'city' => 'London',
            'country' => 'United Kingdom',
            'event_date' => now()->toDateString(),
            'start_time' => now()->subHour()->format('H:i:s'),
            'end_time' => now()->addHours(4)->format('H:i:s'),
            'regular_price' => 45000,
            'regular_quantity' => 300,
        ]);

        // Live event in Austin, Texas (not in hardcoded hub list — verifies arbitrary global city support!)
        $austinEvent = Event::create([
            'event_name' => 'Austin Sixth Street Jam',
            'category' => 'Music',
            'organizer_id' => $organizer->id,
            'location' => '6th Street, Austin, USA',
            'venue' => 'Mohawk Austin',
            'latitude' => 30.2701,
            'longitude' => -97.7362,
            'city' => 'Austin',
            'country' => 'United States',
            'event_date' => now()->toDateString(),
            'start_time' => now()->subHour()->format('H:i:s'),
            'end_time' => now()->addHours(4)->format('H:i:s'),
            'regular_price' => 30000,
            'regular_quantity' => 250,
        ]);

        $creator = User::factory()->create([
            'promoter_cash_balance' => 50000,
        ]);
        Sanctum::actingAs($creator);

        // Presence ping in London tags London (never Kampala)
        $this->postJson('/api/v1/map/presence', [
            'lat' => 51.5074,
            'lng' => -0.1278,
            'city' => 'London',
        ])->assertOk()->assertJsonPath('data.city', 'London');

        // Bounding-box query over London returns Shoreditch Rooftop Sessions, not Austin
        $londonMap = $this->getJson('/api/v1/map/heatmap?min_lat=51.2&max_lat=51.8&min_lng=-0.5&max_lng=0.3')
            ->assertOk()
            ->json('data.hotspots');
        $this->assertCount(1, $londonMap);
        $this->assertEquals($londonEvent->id, $londonMap[0]['entity_id']);
        $this->assertEquals('London', $londonMap[0]['city']);
        $this->assertEquals('United Kingdom', $londonMap[0]['country']);

        // Global regions dynamically include both London and Austin
        $regions = $this->getJson('/api/v1/map/regions')->assertOk()->json('data.regions');
        $names = collect($regions)->pluck('name')->all();
        $this->assertContains('London', $names);
        $this->assertContains('Austin', $names);

        // International PayPal & Bank Transfer promoter cashouts work seamlessly
        $this->postJson('/api/v1/promoter/payouts', [
            'amount' => 15000,
            'channel' => 'paypal',
            'destination' => 'creator@globalstage.co.uk',
            'account_name' => 'Global Creator',
            'currency' => 'GBP',
            'country_code' => 'GB',
        ])->assertStatus(201)
            ->assertJsonPath('data.payout.channel', 'paypal')
            ->assertJsonPath('data.payout.destination', 'creator@globalstage.co.uk')
            ->assertJsonPath('data.payout.currency', 'GBP');

        $this->postJson('/api/v1/promoter/payouts', [
            'amount' => 15000,
            'channel' => 'bank_transfer',
            'destination' => 'GB29NWBK60161331926819',
            'account_name' => 'Global Creator',
            'currency' => 'EUR',
            'payout_details' => ['bank_name' => 'Revolut', 'swift' => 'REVOGB21'],
        ])->assertStatus(201)
            ->assertJsonPath('data.payout.channel', 'bank_transfer')
            ->assertJsonPath('data.payout.destination', 'GB29NWBK60161331926819');
    }
}
