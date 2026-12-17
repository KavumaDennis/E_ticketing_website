<?php

namespace Tests\Feature\ApiV1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Contact discovery is the one place where the app touches other people's phone numbers, so
 * these tests pin down both halves of the promise: the number a user owns is stored in one
 * normalised form, and the address book handed to the server is a list of throwaway hashes
 * that reveal nothing about the contacts who did not match.
 */
class ContactMatchTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $friend;

    protected function setUp(): void
    {
        parent::setUp();

        $this->me = User::factory()->create(['first_name' => 'Me', 'last_name' => 'Test']);
        $this->friend = User::factory()->create(['first_name' => 'Friend', 'last_name' => 'Test']);
    }

    private function hash(string $raw): string
    {
        return User::hashPhone(User::normalisePhone($raw));
    }

    public function test_phone_is_normalised_and_hashed_when_saved(): void
    {
        $response = $this->actingAs($this->me)->putJson("/api/v1/users/{$this->me->id}", [
            'phone' => '+256 772 000 111',
        ]);

        $response->assertStatus(200);

        $this->assertSame('256772000111', $this->me->fresh()->phone);
        $this->assertSame(User::hashPhone('256772000111'), $this->me->fresh()->phone_hash);
    }

    public function test_formatting_variants_become_the_same_number(): void
    {
        foreach (['0772 000 111', '(0772)000-111', '256772000111', '+256772000111', '00256 772 000 111'] as $raw) {
            $this->assertSame('256772000111', User::normalisePhone($raw), $raw.' should normalise');
        }

        $this->assertNull(User::normalisePhone('0772'));
        $this->assertNull(User::normalisePhone('not a number'));
        $this->assertNull(User::normalisePhone(null));
    }

    public function test_unmatchable_phone_is_rejected_and_the_stored_number_survives(): void
    {
        $this->actingAs($this->me)->putJson("/api/v1/users/{$this->me->id}", ['phone' => '0772 000 111'])->assertStatus(200);

        $this->actingAs($this->me)
            ->putJson("/api/v1/users/{$this->me->id}", ['phone' => 'abcdefgh'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        $this->assertSame('256772000111', $this->me->fresh()->phone);
    }

    public function test_clearing_the_phone_clears_its_hash(): void
    {
        $this->actingAs($this->me)->putJson("/api/v1/users/{$this->me->id}", ['phone' => '0772 000 111'])->assertStatus(200);

        $this->actingAs($this->me)->putJson("/api/v1/users/{$this->me->id}", ['phone' => ''])->assertStatus(200);

        $this->assertNull($this->me->fresh()->phone);
        $this->assertNull($this->me->fresh()->phone_hash);
    }

    public function test_other_viewers_never_see_a_phone_number(): void
    {
        $this->friend->update(['phone' => '0700 111 222']);

        $this->actingAs($this->me)->getJson("/api/v1/users/{$this->friend->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.user.phone', null);

        $this->actingAs($this->me)->getJson('/api/v1/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('data.user.phone', null);

        $this->actingAs($this->friend)->getJson('/api/v1/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('data.user.phone', '256700111222');
    }

    public function test_match_finds_only_accounts_holding_that_number(): void
    {
        $this->friend->update(['phone' => '0772 000 111']);
        $stranger = User::factory()->create(['first_name' => 'Stranger']);

        $response = $this->actingAs($this->me)->postJson('/api/v1/users/match-contacts', [
            'phones' => [$this->hash('256772000111'), $this->hash('0704 999 999')],
        ])->assertStatus(200);

        $matched = $response->json('data.matched');

        $this->assertCount(1, $matched);
        $this->assertSame($this->friend->id, $matched[0]['id']);
        $this->assertSame(1, $response->json('data.unmatched_count'));
        // The reply describes a public profile: no number, no email, no hash of anyone else.
        $this->assertArrayNotHasKey('phone', $matched[0]);
        $this->assertArrayNotHasKey('email', $matched[0]);
        $this->assertNotSame($stranger->id, $matched[0]['id']);
    }

    public function test_the_viewer_is_never_matched_against_their_own_number(): void
    {
        $this->me->update(['phone' => '0772 000 111']);

        $this->actingAs($this->me)->postJson('/api/v1/users/match-contacts', [
            'phones' => [$this->hash('0772 000 111')],
        ])->assertStatus(200)
            ->assertJsonPath('data.matched', [])
            ->assertJsonPath('data.matched_count', 0);
    }

    public function test_match_reports_how_the_viewer_already_relates_to_a_contact(): void
    {
        $this->friend->update(['phone' => '0772 000 111']);
        $this->me->following()->create(['following_id' => $this->friend->id]);

        $row = $this->actingAs($this->me)->postJson('/api/v1/users/match-contacts', [
            'phones' => [$this->hash('0772 000 111')],
        ])->assertStatus(200)->json('data.matched.0');

        $this->assertTrue($row['is_following']);
        $this->assertFalse($row['is_followed_by']);
        $this->assertFalse($row['is_friend']);
    }

    public function test_following_a_matched_contact_persists_into_the_next_match(): void
    {
        $this->friend->update(['phone' => '0772 000 111']);
        $phones = [$this->hash('0772 000 111')];

        $this->actingAs($this->me)->postJson("/api/v1/users/{$this->friend->id}/follow")->assertStatus(200);

        $this->assertTrue($this->me->fresh()->isFollowing($this->friend->id));
        $this->assertTrue(
            $this->actingAs($this->me)->postJson('/api/v1/users/match-contacts', ['phones' => $phones])
                ->assertStatus(200)->json('data.matched.0.is_following')
        );
    }

    public function test_search_reports_follow_state_only_for_a_signed_in_viewer(): void
    {
        $this->actingAs($this->me)->postJson("/api/v1/users/{$this->friend->id}/follow")->assertStatus(200);

        $row = $this->actingAs($this->me)->getJson('/api/v1/users/search?q=Friend')
            ->assertStatus(200)
            ->assertJsonPath('data.users.0.id', $this->friend->id)
            ->json('data.users.0');

        $this->assertTrue($row['is_following']);
        $this->assertFalse($row['is_friend']);
    }

    public function test_search_for_a_guest_exposes_no_follow_state_or_number(): void
    {
        $this->friend->update(['phone' => '0772 000 111']);

        $guest = $this->getJson('/api/v1/users/search?q=Friend')->assertStatus(200)->json('data.users.0');

        $this->assertArrayNotHasKey('is_following', $guest);
        $this->assertArrayNotHasKey('phone', $guest);
    }

    public function test_matching_requires_authentication(): void
    {
        $this->postJson('/api/v1/users/match-contacts', ['phones' => [$this->hash('0772 000 111')]])
            ->assertStatus(401);
    }

    public function test_malformed_and_oversized_batches_are_rejected(): void
    {
        $this->actingAs($this->me)->postJson('/api/v1/users/match-contacts', ['phones' => ['772000111']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phones.0');

        $this->actingAs($this->me)->postJson('/api/v1/users/match-contacts', ['phones' => ['ZZZZ']])
            ->assertStatus(422);

        $this->actingAs($this->me)->postJson('/api/v1/users/match-contacts', [
            'phones' => array_fill(0, 1001, $this->hash('0772 000 111')),
        ])->assertStatus(422)->assertJsonValidationErrors('phones');
    }

    public function test_matching_stores_nothing_about_the_contacts_sent(): void
    {
        $this->friend->update(['phone' => '0772 000 111']);
        $usersBefore = User::count();

        $this->actingAs($this->me)->postJson('/api/v1/users/match-contacts', [
            'phones' => [$this->hash('0772 000 111'), $this->hash('0704 999 999')],
        ])->assertStatus(200);

        $this->assertSame($usersBefore, User::count());
        $this->assertSame(0, $this->friend->notifications()->count());
        $this->assertSame('256772000111', $this->friend->fresh()->phone);
    }
}
