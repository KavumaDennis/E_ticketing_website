<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HypeChallengeTest extends TestCase
{
    use RefreshDatabase;

    private function createEvent(): array
    {
        $orgUser = User::factory()->create();
        $organizer = Organizer::create([
            'user_id' => $orgUser->id,
            'business_name' => 'Vibe Factory',
            'business_email' => 'vibe@akavaako.test',
        ]);
        $event = Event::create([
            'event_name' => 'Roast & Rhyme XL',
            'category' => 'Music',
            'organizer_id' => $organizer->id,
            'location' => 'Entebbe',
            'venue' => 'Jahazi Pier',
            'event_date' => now()->addDays(14)->toDateString(),
            'start_time' => '14:00:00',
            'end_time' => '23:00:00',
            'regular_price' => 70000,
            'regular_quantity' => 300,
            'vip_price' => 150000,
            'vip_quantity' => 80,
        ]);

        return [$orgUser, $event];
    }

    public function test_hype_challenge_lifecycle_and_media_kit_upload(): void
    {
        Storage::fake('public');
        [$orgUser, $event] = $this->createEvent();
        $creator = User::factory()->create();

        // Organizer creates a Hype Challenge & uploads an Official Media Kit poster
        Sanctum::actingAs($orgUser);
        $chRes = $this->postJson("/api/v1/events/{$event->id}/challenges", [
            'title' => 'Best Outfit Reveal Challenge',
            'hashtag' => '#RoastFitCheck',
            'prize_summary' => 'VIP Pass + UGX 50,000 + 3,000 Tokens',
            'reward_tokens' => 3000,
            'reward_cash_ugx' => 50000,
            'free_ticket_tier' => 'vip',
        ])->assertCreated();

        $challengeId = $chRes->json('data.challenge.id');

        $kitRes = $this->post("/api/v1/events/{$event->id}/media-kit", [
            'title' => 'Official Lineup Poster',
            'asset_type' => 'poster',
            'file' => UploadedFile::fake()->image('poster.jpg', 800, 1200),
        ])->assertCreated();
        $assetId = $kitRes->json('data.asset.id');

        // Creator downloads media kit and submits a Trend entering the challenge
        Sanctum::actingAs($creator);
        $this->postJson("/api/v1/media-kit/{$assetId}/download")
            ->assertOk()
            ->assertJsonPath('data.asset.downloads_count', 1);

        $trendRes = $this->postJson('/api/v1/trends', [
            'caption' => 'Ready for #RoastFitCheck!',
            'event_id' => $event->id,
            'challenge_id' => $challengeId,
        ])->assertCreated();

        $entriesRes = $this->getJson("/api/v1/challenges/{$challengeId}/entries")->assertOk();
        $this->assertCount(1, $entriesRes->json('data.entries'));
        $entryId = $entriesRes->json('data.entries.0.id');

        // Organizer crowns creator as winner -> receives tokens + cashable UGX + VIP ticket!
        Sanctum::actingAs($orgUser);
        $this->postJson("/api/v1/challenges/{$challengeId}/winners", [
            'entry_id' => $entryId,
            'rank' => 1,
        ])->assertOk();

        $creator->refresh();
        $this->assertGreaterThanOrEqual(3000, (int) $creator->reward_balance);
        $this->assertEquals(50000.0, (float) $creator->promoter_cash_balance);
        $this->assertDatabaseHas('ticket_purchases', [
            'user_id' => $creator->id,
            'event_id' => $event->id,
            'ticket_type' => 'vip',
            'payment_method' => 'challenge_prize',
            'status' => 'paid',
        ]);
    }
}
