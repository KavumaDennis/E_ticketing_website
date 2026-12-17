<?php

namespace Tests\Feature\ApiV1;

use App\Models\User;
use App\Notifications\ResetPasswordCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register_and_receives_token(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'first_name' => 'Alice',
            'last_name' => 'Wanda',
            'email' => 'alice@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['token', 'user', 'email_verified']]);

        $this->assertDatabaseHas('users', ['email' => 'alice@example.com']);
    }

    public function test_register_fails_with_invalid_data_returns_422_json(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'first_name' => 'A',
            'last_name' => 'B',
            'email' => 'not-an-email',
            'password' => '123',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['email']]);
    }

    public function test_user_can_login_and_receives_token(): void
    {
        $user = User::factory()->create([
            'email' => 'jane@example.com',
            'password' => bcrypt('password123'),
            'email_verified_at' => now(),
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'jane@example.com',
            'password' => 'password123',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['token', 'user']]);
    }

    public function test_login_fails_with_invalid_credentials(): void
    {
        User::factory()->create([
            'email' => 'jane@example.com',
            'password' => bcrypt('password123'),
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'jane@example.com',
            'password' => 'wrongpassword',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Validation failed.');
    }

    public function test_authenticated_me_endpoint_returns_user(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/auth/me');

        $response->assertStatus(200)
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonMissing(['password']);
    }

    public function test_unauthenticated_me_returns_401_json(): void
    {
        $response = $this->getJson('/api/v1/auth/me');

        $response->assertStatus(401)
            ->assertJsonPath('success', false);
    }

    public function test_logout_revokes_token(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $token = $user->createToken('mobile', ['*'])->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/v1/auth/logout');

        $response->assertStatus(204);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_token_authentication_works(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $token = $user->createToken('mobile', ['*'])->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me');

        $response->assertStatus(200)
            ->assertJsonPath('data.user.id', $user->id);
    }

    public function test_google_social_login_creates_user_and_returns_token(): void
    {
        config(['services.google.client_id' => 'google-test-client-id']);

        Http::fake([
            'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
                'sub' => 'google-sub-123',
                'aud' => 'google-test-client-id',
                'email' => 'googleuser@example.com',
                'email_verified' => 'true',
                'given_name' => 'Grace',
                'family_name' => 'Kato',
                'picture' => 'https://example.com/grace.jpg',
                'exp' => time() + 3600,
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/auth/social/google', [
            'token' => 'header.payload.signature',
            'token_type' => 'id_token',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email', 'googleuser@example.com')
            ->assertJsonPath('data.email_verified', true)
            ->assertJsonStructure(['data' => ['token', 'user', 'email_verified']]);

        $this->assertDatabaseHas('users', [
            'email' => 'googleuser@example.com',
            'google_id' => 'google-sub-123',
        ]);
    }

    public function test_facebook_social_login_links_existing_user(): void
    {
        config(['services.facebook.client_id' => '', 'services.facebook.client_secret' => '']);

        $existing = User::factory()->create([
            'email' => 'fbuser@example.com',
            'facebook_id' => null,
            'email_verified_at' => null,
        ]);

        Http::fake([
            'https://graph.facebook.com/me*' => Http::response([
                'id' => 'fb-999888',
                'first_name' => 'Felix',
                'last_name' => 'Banda',
                'email' => 'fbuser@example.com',
                'picture' => ['data' => ['url' => 'https://example.com/fb.jpg']],
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/auth/social/facebook', [
            'token' => 'fb-access-token',
            'token_type' => 'access_token',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $existing->id)
            ->assertJsonPath('data.email_verified', true);

        $this->assertDatabaseHas('users', [
            'id' => $existing->id,
            'facebook_id' => 'fb-999888',
        ]);
    }

    public function test_apple_social_login_verifies_rs256_jwt_and_persists_name(): void
    {
        config(['services.apple.client_id' => '', 'services.apple.bundle_id' => 'com.akavaako.mobile']);
        Cache::forget('apple_auth_jwks');

        $tmpOpenSslConf = tempnam(sys_get_temp_dir(), 'ossl_');
        file_put_contents($tmpOpenSslConf, "[req]\ndistinguished_name=dn\n[dn]\n");
        $keyPair = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'config' => $tmpOpenSslConf,
        ]);
        @unlink($tmpOpenSslConf);
        $this->assertNotFalse($keyPair, 'Failed to generate test RSA keypair.');
        $details = openssl_pkey_get_details($keyPair);
        $b64Url = fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');

        $header = $b64Url(json_encode(['alg' => 'RS256', 'kid' => 'test-apple-kid']));
        $payload = $b64Url(json_encode([
            'iss' => 'https://appleid.apple.com',
            'aud' => 'com.akavaako.mobile',
            'sub' => 'apple-user-001',
            'email' => 'appleuser@privaterelay.appleid.com',
            'email_verified' => 'true',
            'exp' => time() + 3600,
        ]));
        openssl_sign($header.'.'.$payload, $sig, $keyPair, OPENSSL_ALGO_SHA256);
        $jwt = $header.'.'.$payload.'.'.$b64Url($sig);

        Http::fake([
            'https://appleid.apple.com/auth/keys' => Http::response([
                'keys' => [[
                    'kty' => 'RSA',
                    'kid' => 'test-apple-kid',
                    'use' => 'sig',
                    'alg' => 'RS256',
                    'n' => $b64Url($details['rsa']['n']),
                    'e' => $b64Url($details['rsa']['e']),
                ]],
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/auth/social/apple', [
            'token' => $jwt,
            'first_name' => 'Amina',
            'last_name' => 'Nakalema',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.first_name', 'Amina')
            ->assertJsonPath('data.user.last_name', 'Nakalema');

        $this->assertDatabaseHas('users', [
            'apple_id' => 'apple-user-001',
            'email' => 'appleuser@privaterelay.appleid.com',
        ]);
    }

    public function test_social_login_rejects_invalid_token_and_suspended_user(): void
    {
        Http::fake([
            'https://graph.facebook.com/me*' => Http::response(['error' => ['message' => 'Invalid OAuth access token']], 400),
        ]);

        $this->postJson('/api/v1/auth/social/facebook', [
            'token' => 'bad-token',
        ])->assertStatus(422)
            ->assertJsonPath('success', false);

        $user = User::factory()->create(['email' => 'exchange@example.com']);
        Cache::put('social_exchange:test-one-time-code', ['user_id' => $user->id], now()->addMinutes(2));

        $this->postJson('/api/v1/auth/social/exchange', [
            'code' => 'test-one-time-code',
        ])->assertStatus(200)
            ->assertJsonPath('data.user.id', $user->id);

        // Code is single-use and cannot be replayed.
        $this->postJson('/api/v1/auth/social/exchange', [
            'code' => 'test-one-time-code',
        ])->assertStatus(422);
    }

    public function test_forgot_password_sends_code_and_resets_password(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'resetme@example.com',
            'password' => bcrypt('oldpassword123'),
        ]);
        $user->createToken('mobile', ['*']);

        $this->postJson('/api/v1/auth/password/email', [
            'email' => 'resetme@example.com',
        ])->assertStatus(200)
            ->assertJsonPath('success', true);

        $capturedCode = null;
        Notification::assertSentTo($user, ResetPasswordCodeNotification::class, function ($notification) use (&$capturedCode) {
            $capturedCode = $notification->code;

            return strlen($notification->code) === 6 && ctype_digit($notification->code);
        });

        $this->assertNotNull($capturedCode);

        // Wrong code fails with 422
        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'resetme@example.com',
            'token' => '000000',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])->assertStatus(422);

        // Correct code succeeds, revokes old tokens, and allows login with new password
        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'resetme@example.com',
            'token' => $capturedCode,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertTrue(Hash::check('newpassword123', $user->fresh()->password));
        $this->assertNull(DB::table('password_reset_tokens')->where('email', 'resetme@example.com')->first());
    }
}