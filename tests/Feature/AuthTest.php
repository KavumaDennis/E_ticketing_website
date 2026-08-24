<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that the login page loads successfully.
     */
    public function test_login_page_renders_successfully(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
        $response->assertSee('Log In');
    }

    /**
     * Test that a user can login with correct credentials.
     */
    public function test_user_can_login_with_correct_credentials(): void
    {
        $user = User::factory()->create([
            'email' => 'jane@example.com',
            'password' => bcrypt('password123'),
            'email_verified_at' => now(), // ensure they are verified so they redirect to home
        ]);

        $response = $this->post('/login', [
            'email' => 'jane@example.com',
            'password' => 'password123',
        ]);

        $response->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($user);
    }

    /**
     * Test that unverified users are redirected to the verification notice.
     */
    public function test_unverified_user_is_redirected_to_verification_notice(): void
    {
        $user = User::factory()->create([
            'email' => 'unverified@example.com',
            'password' => bcrypt('password123'),
            'email_verified_at' => null, // not verified
        ]);

        $response = $this->post('/login', [
            'email' => 'unverified@example.com',
            'password' => 'password123',
        ]);

        $response->assertRedirect(route('verification.notice'));
    }

    /**
     * Test that standard validation prevents invalid logins.
     */
    public function test_login_fails_with_invalid_credentials(): void
    {
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password' => bcrypt('password123'),
        ]);

        $response = $this->post('/login', [
            'email' => 'user@example.com',
            'password' => 'wrongpassword',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    /**
     * Test that sign up works successfully with valid data.
     */
    public function test_user_can_signup_successfully(): void
    {
        $response = $this->post('/signup', [
            'first_name' => 'Alexander',
            'last_name' => 'Kavuma',
            'email' => 'alex@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertRedirect(route('verification.notice'));
        $this->assertDatabaseHas('users', [
            'email' => 'alex@example.com',
            'first_name' => 'Alexander',
            'last_name' => 'Kavuma',
        ]);
    }

    /**
     * Test that validation fails for weak or short names/passwords.
     */
    public function test_signup_fails_with_invalid_inputs(): void
    {
        $response = $this->post('/signup', [
            'first_name' => 'Al', // too short, min is 4
            'last_name' => 'Ka',  // too short, min is 4
            'email' => 'invalid-email',
            'password' => '123',  // too short, min is 8
            'password_confirmation' => 'abc', // mismatched
        ]);

        $response->assertSessionHasErrors(['first_name', 'last_name', 'email', 'password']);
    }

    /**
     * Test that user can logout.
     */
    public function test_user_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $response->assertRedirect(route('show.login'));
        $this->assertGuest();
    }
}
