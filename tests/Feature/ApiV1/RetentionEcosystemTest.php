<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\EventWishlistItem;
use App\Models\Message;
use App\Models\Organizer;
use App\Models\PulseMoment;
use App\Models\Ticket;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Services\AttendanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RetentionEcosystemTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_interconnected_retention_ecosystem_end_to_end(): void
    {
        $orgUser = User::factory()->create();
        $organizer = Organizer::create([
            'user_id' => $orgUser->id,
            'business_name' => 'Global Stage Collective',
            'business_email' => 'stage@akavaako.test',
        ]);

        $event = Event::create([
            'event_name' => 'Neon Warehouse Live',
            'category' => 'Music',
            'organizer_id' => $organizer->id,
            'location' => 'Shoreditch, London',
            'venue' => 'Village Underground',
            'latitude' => 51.5255,
            'longitude' => -0.0785,
            'city' => 'London',
            'country' => 'United Kingdom',
            'event_date' => now()->toDateString(),
            'start_time' => now()->subHour()->format('H:i:s'),
            'end_time' => now()->addHours(4)->format('H:i:s'),
            'regular_price' => 50000,
            'regular_quantity' => 300,
        ]);

        $alice = User::factory()->create(['reward_balance' => 1000]);
        $bob = User::factory()->create(['reward_balance' => 5000]);

        // 1. Verified Door QR Check-In auto-mints an Event Passport Stamp + Outside Streak!
        $purchase = TicketPurchase::create([
            'user_id' => $alice->id,
            'event_id' => $event->id,
            'ticket_type' => 'regular',
            'quantity' => 2,
            'base_total' => 100000,
            'service_fee' => 5000,
            'total' => 105000,
            'currency' => 'UGX',
            'status' => 'paid',
            'paid_at' => now()->subMinutes(10),
            'referred_by_user_id' => $bob->id,
        ]);

        $ticket = Ticket::create([
            'ticket_purchase_id' => $purchase->id,
            'event_id' => $event->id,
            'ticket_code' => 'TKT'.strtoupper(Str::random(8)),
            'ticket_type' => 'regular',
            'quantity' => 1,
        ]);

        $checkInResult = app(AttendanceService::class)->checkIn($event, $ticket->ticket_code, $orgUser);
        $this->assertEquals(AttendanceService::OK, $checkInResult['result']);

        Sanctum::actingAs($alice);

        $passport = $this->getJson("/api/v1/users/{$alice->id}/passport")
            ->assertOk()
            ->json('data');

        $this->assertEquals(1, $passport['verified_events_count']);
        $this->assertEquals(1, $passport['outside_streak_months']);
        $this->assertEquals('London', $passport['stamps'][0]['city']);

        // 2. Weekly Tastemakers surfaces Bob (who drove 2 tickets)
        $tastemakers = $this->getJson('/api/v1/tastemakers/weekly?city=London')
            ->assertOk()
            ->json('data.tastemakers');
        $this->assertNotEmpty($tastemakers);
        $this->assertEquals($bob->id, $tastemakers[0]['user']['id']);
        $this->assertEquals('scout', $tastemakers[0]['tastemaker']['tier']);

        // 3. Weekend Move Poll ("Vote My Move") + Voting
        $pollRes = $this->postJson('/api/v1/vibe-polls', [
            'question' => 'Where is the move tonight?',
            'city' => 'London',
            'options' => [
                ['label' => 'Neon Warehouse Live', 'event_id' => $event->id],
                ['label' => 'Rooftop Sunset Lounge'],
            ],
        ])->assertStatus(201);

        $pollId = $pollRes->json('data.poll.id');
        $optionId = $pollRes->json('data.poll.options.0.id');

        Sanctum::actingAs($bob);
        $this->postJson("/api/v1/vibe-polls/{$pollId}/vote", ['option_id' => $optionId])
            ->assertOk()
            ->assertJsonPath('data.poll.total_votes', 1)
            ->assertJsonPath('data.poll.options.0.percent', 100);

        // 4. Wishlist Group Chip-In Pool -> Auto-Fulfills Ticket + Drops In-Chat Gift Reveal!
        $wishAlice = EventWishlistItem::create([
            'user_id' => $alice->id,
            'event_id' => $event->id,
            'preferred_ticket_type' => 'regular',
            'visibility' => 'public',
        ]);
        // Bob also wishes for the same event -> triggers Vibe Twins overlap!
        EventWishlistItem::create([
            'user_id' => $bob->id,
            'event_id' => $event->id,
            'preferred_ticket_type' => 'regular',
            'visibility' => 'public',
        ]);

        Sanctum::actingAs($alice);
        $poolRes = $this->postJson("/api/v1/wishlist/{$wishAlice->id}/pool", [
            'ticket_tier' => 'regular',
            'occasion_label' => 'My Birthday',
        ])->assertStatus(201);
        $poolId = $poolRes->json('data.pool.id');

        Sanctum::actingAs($bob);
        $chipRes = $this->postJson("/api/v1/wishlist/pools/{$poolId}/contribute", [
            'amount' => 50000,
            'message' => 'Happy birthday Alice! Enjoy the show!',
        ])->assertStatus(201);

        $this->assertTrue($chipRes->json('data.just_funded'));
        $this->assertEquals('funded', $chipRes->json('data.pool.status'));
        $this->assertNotNull($chipRes->json('data.conversation_id'));
        $this->assertTrue(
            Message::where('conversation_id', $chipRes->json('data.conversation_id'))
                ->where('type', 'gift_reveal')
                ->exists()
        );

        // 5. Organizer launches Vibe Map Flash Boost Drop -> appears on Heatmap -> Bob claims it!
        Sanctum::actingAs($orgUser);
        $dropRes = $this->postJson("/api/v1/events/{$event->id}/flash-drops", [
            'title' => '30% Off Next 20 Entries',
            'perk_type' => 'discount_percent',
            'discount_percent' => 30,
            'max_claims' => 20,
            'radius_km' => 15,
            'duration_minutes' => 60,
        ])->assertStatus(201);
        $dropId = $dropRes->json('data.flash_drop.id');

        $heatmap = $this->getJson('/api/v1/map/heatmap?city=London')->assertOk()->json('data.hotspots');
        $this->assertNotEmpty($heatmap[0]['flash_drops']);
        $this->assertEquals($dropId, $heatmap[0]['flash_drops'][0]['id']);

        Sanctum::actingAs($bob);
        $this->postJson("/api/v1/map/flash-drops/{$dropId}/claim", [
            'lat' => 51.5250,
            'lng' => -0.0780,
        ])->assertStatus(201)->assertJsonPath('data.flash_drop.claims_count', 1);

        // 6. In-The-Crowd Live Icebreakers + Vibe Twins Radar (including omitted zone_label)
        Sanctum::actingAs($alice);
        $this->postJson("/api/v1/events/{$event->id}/crowd-prompts", [
            'prompt_type' => 'stage_check',
            'body' => 'Vibes without optional zone label!',
        ])->assertStatus(201)->assertJsonPath('data.prompt.zone_label', null);

        $promptRes = $this->postJson("/api/v1/events/{$event->id}/crowd-prompts", [
            'prompt_type' => 'stage_check',
            'body' => 'Front left of main stage — sound is insane!',
            'zone_label' => 'Main Stage',
        ])->assertStatus(201)->assertJsonPath('data.prompt.is_verified_attendee', true);

        $promptId = $promptRes->json('data.prompt.id');
        $this->postJson("/api/v1/crowd-prompts/{$promptId}/react", ['reaction' => 'fire'])
            ->assertOk()
            ->assertJsonPath('data.prompt.fire_count', 1);

        $twins = $this->getJson('/api/v1/matches/vibe-twins')->assertOk()->json('data.twins');
        $this->assertNotEmpty($twins);
        $this->assertEquals($bob->id, $twins[0]['user']['id']);

        // 7. Morning-After Live Aftermovie Recap
        PulseMoment::create([
            'uuid' => (string) Str::uuid(),
            'event_id' => $event->id,
            'user_id' => $alice->id,
            'media_type' => 'image',
            'media_path' => 'pulse/aftermovie-1.jpg',
            'mime_type' => 'image/jpeg',
            'moderation_status' => 'approved',
            'caption' => 'Best drop of the night!',
        ]);

        $aftermovie = $this->getJson("/api/v1/events/{$event->id}/aftermovie")
            ->assertOk()
            ->json('data');
        $this->assertNotNull($aftermovie['my_stamp']);
        $this->assertCount(1, $aftermovie['top_moments']);

        // 8. Unified Home Live Pulse aggregates live items + viewer streak
        $livePulse = $this->getJson('/api/v1/home/live-pulse')
            ->assertOk()
            ->json('data');
        $this->assertEquals(1, $livePulse['viewer']['outside_streak_months']);
        $this->assertNotEmpty($livePulse['items']);
    }
}
