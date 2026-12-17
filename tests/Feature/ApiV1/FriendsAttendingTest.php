<?php

namespace Tests\Feature\ApiV1;

use App\Models\Event;
use App\Models\Organizer;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Models\UserFollow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FriendsAttendingTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->viewer = User::factory()->create(['email_verified_at' => now()]);

        $organizerUser = User::factory()->create();
        $organizer = Organizer::factory()->create(['user_id' => $organizerUser->id]);
        $this->event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'event_date' => now()->addDays(7)->toDateString(),
        ]);
    }

    public function test_paid_ticket_is_labelled_as_ticketed_not_verified(): void
    {
        $friend = User::factory()->create(['attendance_visibility' => 'everyone']);
        $this->follow($this->viewer, $friend);
        $this->paidPurchase($friend);

        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/friends-attending")
            ->assertOk()
            ->assertJsonPath('data.summary.count', 1)
            ->assertJsonPath('data.attendees.0.status', 'ticketed')
            ->assertJsonPath('data.attendees.0.status_label', 'Has a ticket');
    }

    public function test_only_a_check_in_is_reported_as_verified_attendance(): void
    {
        $friend = User::factory()->create(['attendance_visibility' => 'everyone']);
        $this->follow($this->viewer, $friend);
        $this->checkIn($friend);

        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/friends-attending")
            ->assertOk()
            ->assertJsonPath('data.attendees.0.status', 'verified')
            ->assertJsonPath('data.attendees.0.status_label', 'Verified attendee')
            ->assertJsonPath('data.summary.label', '1 person you follow is attending');
    }

    public function test_mutual_privacy_hides_a_one_way_follow(): void
    {
        $friend = User::factory()->create(['attendance_visibility' => 'mutual']);
        $this->follow($this->viewer, $friend);
        $this->paidPurchase($friend);

        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/friends-attending")
            ->assertOk()
            ->assertJsonPath('data.summary.count', 0)
            ->assertJsonPath('data.summary.hidden_by_privacy', 1);

        $this->follow($friend, $this->viewer);

        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/events/{$this->event->id}/friends-attending")
            ->assertOk()
            ->assertJsonPath('data.summary.count', 1)
            ->assertJsonPath('data.attendees.0.is_mutual', true);
    }

    public function test_profile_attendance_stats_obey_the_privacy_setting(): void
    {
        $friend = User::factory()->create(['attendance_visibility' => 'only_me']);
        $this->follow($this->viewer, $friend);
        $this->checkIn($friend);

        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/users/{$friend->id}")
            ->assertOk()
            ->assertJsonPath('data.stats.events_attended_count', 0)
            ->assertJsonPath('data.stats.attendance_visible', false);

        $friend->forceFill(['attendance_visibility' => 'everyone'])->save();

        $this->actingAs($this->viewer, 'sanctum')
            ->getJson("/api/v1/users/{$friend->id}")
            ->assertOk()
            ->assertJsonPath('data.stats.events_attended_count', 1)
            ->assertJsonPath('data.stats.attendance_visible', true);
    }

    private function follow(User $follower, User $following): void
    {
        UserFollow::firstOrCreate([
            'follower_id' => $follower->id,
            'following_id' => $following->id,
        ]);
    }

    private function paidPurchase(User $buyer): TicketPurchase
    {
        return TicketPurchase::create([
            'user_id' => $buyer->id,
            'event_id' => $this->event->id,
            'ticket_type' => 'regular',
            'quantity' => 1,
            'total' => 1000,
            'base_total' => 1000,
            'phone' => '0700000000',
            'reference_id' => 'ref-'.uniqid(),
            'status' => 'paid',
            'paid_at' => now(),
        ]);
    }

    private function checkIn(User $holder): TicketCheckIn
    {
        $purchase = $this->paidPurchase($holder);

        $ticket = Ticket::create([
            'ticket_purchase_id' => $purchase->id,
            'event_id' => $this->event->id,
            'ticket_code' => 'TICKET-'.uniqid(),
            'ticket_type' => 'regular',
            'quantity' => 1,
        ]);

        return TicketCheckIn::create([
            'ticket_id' => $ticket->id,
            'event_id' => $this->event->id,
            'user_id' => $holder->id,
            'scanned_by_role' => 'owner',
            'ticket_code' => $ticket->ticket_code,
            'checked_in_at' => now(),
        ]);
    }
}
