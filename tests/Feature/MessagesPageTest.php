<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessagesPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_messages_page_renders_without_undefined_variables(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($user)->get('/user/dashboard/messages');

        $response->assertStatus(200);
        $response->assertSee('Direct messages');
    }
}
