<?php

namespace Tests\Feature\ApiV1;

use App\Models\DailyPlan;
use App\Models\Place;
use App\Models\User;
use App\Models\VenueClaim;
use Database\Seeders\PlaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlacesPlansTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['email_verified_at' => now()]);
        $this->seed(PlaceSeeder::class);
    }

    public function test_places_search_and_detail(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/places?q=gaba')
            ->assertStatus(200)
            ->assertJsonPath('data.places.0.name', 'Gaba Beach');

        $place = Place::where('name', 'Gaba Beach')->first();

        $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/places/{$place->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.place.name', 'Gaba Beach');
    }

    public function test_trending_filter(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/places?trending=1');

        $response->assertStatus(200);

        foreach ($response->json('data.places') as $place) {
            $this->assertTrue((bool) $place['trending']);
        }
    }

    public function test_venue_claim_creates_pending_request(): void
    {
        $place = Place::first();

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/places/{$place->id}/claim", [
                'business_name' => 'My Business',
                'evidence' => 'I own this place.',
            ])->assertStatus(201)
            ->assertJsonPath('data.claim.status', 'pending');

        $this->assertFalse($place->fresh()->claimed);
        $this->assertDatabaseHas('venue_claims', [
            'place_id' => $place->id,
            'user_id' => $this->user->id,
            'status' => 'pending',
        ]);
    }

    public function test_duplicate_claim_rejected(): void
    {
        $place = Place::first();

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/places/{$place->id}/claim", [])
            ->assertStatus(201);

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/places/{$place->id}/claim", [])
            ->assertStatus(422);
    }

    public function test_daily_plans_crud_and_privacy(): void
    {
        $place = Place::first();

        $id = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/daily-plans', [
                'title' => 'Evening at Gaba',
                'kind' => 'venue',
                'place_id' => $place->id,
                'visibility' => 'only_me',
            ])->assertStatus(201)
            ->json('data.plan.id');

        $other = User::factory()->create(['email_verified_at' => now()]);

        $otherPlans = $this->actingAs($other, 'sanctum')
            ->getJson("/api/v1/daily-plans?user_id={$this->user->id}")
            ->json('data.plans');

        $this->assertCount(0, $otherPlans);

        $this->actingAs($this->user, 'sanctum')
            ->putJson("/api/v1/daily-plans/{$id}", ['visibility' => 'public'])
            ->assertStatus(200);

        $otherPlans = $this->actingAs($other, 'sanctum')
            ->getJson("/api/v1/daily-plans?user_id={$this->user->id}")
            ->json('data.plans');

        $this->assertCount(1, $otherPlans);

        $this->actingAs($other, 'sanctum')
            ->putJson("/api/v1/daily-plans/{$id}", ['title' => 'Hijacked'])
            ->assertStatus(403);

        $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/daily-plans/{$id}")
            ->assertStatus(204);

        $this->assertDatabaseMissing('daily_plans', ['id' => $id]);
    }

    public function test_plans_reorder(): void
    {
        $ids = [];
        foreach (['A', 'B', 'C'] as $title) {
            $ids[] = $this->actingAs($this->user, 'sanctum')
                ->postJson('/api/v1/daily-plans', ['title' => $title])
                ->json('data.plan.id');
        }

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/daily-plans/reorder', [
                'ordered_ids' => array_reverse($ids),
            ])->assertStatus(200);

        $this->assertSame(
            array_reverse($ids),
            DailyPlan::where('user_id', $this->user->id)
                ->orderBy('sort_order')
                ->pluck('id')
                ->all()
        );
    }

    public function test_user_search_never_exposes_email(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/users/search?q='.$this->user->username);

        $response->assertStatus(200);

        foreach ($response->json('data.users') as $found) {
            $this->assertArrayNotHasKey('email', $found);
        }
    }

    public function test_user_search_requires_query(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/users/search?q=x')
            ->assertStatus(422);
    }
}
