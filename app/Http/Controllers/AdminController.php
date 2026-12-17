<?php

namespace App\Http\Controllers;

use App\Models\ChatCall;
use App\Models\Conversation;
use App\Models\DailyPlan;
use App\Models\Event;
use App\Models\EventComment;
use App\Models\EventCommunity;
use App\Models\EventCrowdPrompt;
use App\Models\EventHypeChallenge;
use App\Models\EventMarketingCampaign;
use App\Models\EventMatch;
use App\Models\EventPassportStamp;
use App\Models\EventPulseSetting;
use App\Models\EventSquadDrop;
use App\Models\EventWishlistItem;
use App\Models\Experience;
use App\Models\Faq;
use App\Models\MatchRequest;
use App\Models\Memory;
use App\Models\Organizer;
use App\Models\OrganizerMember;
use App\Models\PaymentFlag;
use App\Models\PayoutRequest;
use App\Models\Place;
use App\Models\Postcard;
use App\Models\PromoCode;
use App\Models\PromoterPayoutRequest;
use App\Models\PulseMoment;
use App\Models\PulseReport;
use App\Models\PulseStream;
use App\Models\Review;
use App\Models\Ticket;
use App\Models\TicketGiftOrder;
use App\Models\TicketPurchase;
use App\Models\Trend;
use App\Models\User;
use App\Models\VenueClaim;
use App\Models\VibeFlashDrop;
use App\Models\VibePoll;
use App\Models\WishlistGiftPool;
use App\Services\RewardService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class AdminController extends Controller
{
    private function safeCount(string $table, callable $query): int
    {
        return Schema::hasTable($table) ? (int) $query() : 0;
    }

    // ADMIN DASHBOARD OVERVIEW
    public function index()
    {
        $totalUsers = User::count();
        $totalOrganizers = Organizer::count();
        $verifiedOrganizers = Schema::hasColumn('organizers', 'is_verified')
            ? Organizer::where('is_verified', true)->count()
            : 0;
        $totalEvents = Event::count();
        $boostedEvents = Event::where('is_boosted', true)->count();

        if (Schema::hasColumn('ticket_purchases', 'total_base')) {
            $totalRevenue = TicketPurchase::where('status', 'paid')->selectRaw('sum(coalesce(total_base, total)) as total')->value('total') ?? 0;
        } elseif (Schema::hasColumn('ticket_purchases', 'base_total')) {
            $totalRevenue = TicketPurchase::where('status', 'paid')->selectRaw('sum(coalesce(base_total, total)) as total')->value('total') ?? 0;
        } else {
            $totalRevenue = TicketPurchase::sum('total') ?? 0;
        }

        $recentUsers = User::latest()->take(6)->get();
        $recentOrders = TicketPurchase::with(['user', 'event'])->latest()->take(6)->get();
        $topOrganizers = Organizer::withCount(['followers', 'events'])->orderByDesc('followers_count')->take(5)->get();
        $upcomingEvents = Event::with('organizer')->where('event_date', '>=', now()->toDateString())
            ->orderBy('event_date')
            ->take(6)
            ->get();

        $pendingPayoutsCount = PayoutRequest::where('status', 'pending')->count();
        $pendingPromoterPayoutsCount = $this->safeCount('promoter_payout_requests', fn () => PromoterPayoutRequest::where('status', 'pending')->count());
        $openPaymentFlagsCount = $this->safeCount('payment_flags', fn () => PaymentFlag::where('status', 'open')->count());
        $openPulseReportsCount = $this->safeCount('pulse_reports', fn () => PulseReport::where('status', 'open')->count());
        $pendingVenueClaimsCount = $this->safeCount('venue_claims', fn () => VenueClaim::where('status', 'pending')->count());
        $reportedMatchRequestsCount = $this->safeCount('match_requests', fn () => MatchRequest::where('reported', true)->count());

        $ecosystemStats = [
            'live_streams' => $this->safeCount('pulse_streams', fn () => PulseStream::where('status', PulseStream::STATUS_ACTIVE)->count()),
            'pulse_moments' => $this->safeCount('pulse_moments', fn () => PulseMoment::count()),
            'postcards' => $this->safeCount('postcards', fn () => Postcard::count()),
            'memories' => $this->safeCount('memories', fn () => Memory::count()),
            'experiences' => $this->safeCount('experiences', fn () => Experience::count()),
            'trends' => Trend::count(),
            'communities' => $this->safeCount('event_communities', fn () => EventCommunity::count()),
            'conversations' => $this->safeCount('conversations', fn () => Conversation::count()),
            'calls' => $this->safeCount('chat_calls', fn () => ChatCall::count()),
            'matches' => $this->safeCount('event_matches', fn () => EventMatch::count()),
            'places' => $this->safeCount('places', fn () => Place::count()),
            'daily_plans' => $this->safeCount('daily_plans', fn () => DailyPlan::count()),
            'wishlists' => $this->safeCount('event_wishlist_items', fn () => EventWishlistItem::count()),
            'gift_orders' => $this->safeCount('ticket_gift_orders', fn () => TicketGiftOrder::count()),
            'gift_pools' => $this->safeCount('wishlist_gift_pools', fn () => WishlistGiftPool::count()),
            'campaigns' => $this->safeCount('event_marketing_campaigns', fn () => EventMarketingCampaign::where('is_enabled', true)->count()),
            'challenges' => $this->safeCount('event_hype_challenges', fn () => EventHypeChallenge::count()),
            'squad_drops' => $this->safeCount('event_squad_drops', fn () => EventSquadDrop::count()),
            'flash_drops' => $this->safeCount('vibe_flash_drops', fn () => VibeFlashDrop::count()),
            'vibe_polls' => $this->safeCount('vibe_polls', fn () => VibePoll::count()),
            'crowd_prompts' => $this->safeCount('event_crowd_prompts', fn () => EventCrowdPrompt::count()),
            'passport_stamps' => $this->safeCount('event_passport_stamps', fn () => EventPassportStamp::count()),
            'tickets' => $this->safeCount('tickets', fn () => Ticket::count()),
        ];

        return view('admin.dashboard', compact(
            'totalUsers',
            'totalOrganizers',
            'verifiedOrganizers',
            'totalEvents',
            'boostedEvents',
            'totalRevenue',
            'recentUsers',
            'recentOrders',
            'topOrganizers',
            'upcomingEvents',
            'pendingPayoutsCount',
            'pendingPromoterPayoutsCount',
            'openPaymentFlagsCount',
            'openPulseReportsCount',
            'pendingVenueClaimsCount',
            'reportedMatchRequestsCount',
            'ecosystemStats'
        ));
    }

    // =========================================================================
    // USERS MANAGEMENT (View, Search, Edit, Token Adjust, Admin Role, Delete)
    // =========================================================================
    public function users(Request $request)
    {
        $query = User::with('organizer')
            ->withCount(['trends']);

        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('first_name', 'like', "%{$s}%")
                    ->orWhere('last_name', 'like', "%{$s}%")
                    ->orWhere('email', 'like', "%{$s}%")
                    ->orWhere('username', 'like', "%{$s}%");
            });
        }

        if ($request->filled('role')) {
            if ($request->role === 'admin') {
                $query->where('is_admin', true);
            } elseif ($request->role === 'organizer') {
                $query->whereHas('organizer');
            } elseif ($request->role === 'user') {
                $query->where('is_admin', false)->whereDoesntHave('organizer');
            }
        }

        $users = $query->latest()->paginate(20)->withQueryString();

        return view('admin.users', compact('users'));
    }

    public function showUser(User $user)
    {
        $user->load('organizer');

        $stats = [
            'tickets' => Schema::hasTable('ticket_purchases') ? TicketPurchase::where('user_id', $user->id)->count() : 0,
            'trends' => Trend::where('user_id', $user->id)->count(),
            'postcards' => Schema::hasTable('postcards') ? Postcard::where('user_id', $user->id)->count() : 0,
            'memories' => Schema::hasTable('memories') ? Memory::where('user_id', $user->id)->count() : 0,
            'wishlists' => Schema::hasTable('event_wishlist_items') ? EventWishlistItem::where('user_id', $user->id)->count() : 0,
            'daily_plans' => Schema::hasTable('daily_plans') ? DailyPlan::where('user_id', $user->id)->count() : 0,
            'passport_stamps' => Schema::hasTable('event_passport_stamps') ? EventPassportStamp::where('user_id', $user->id)->count() : 0,
            'matches' => Schema::hasTable('event_matches')
                ? EventMatch::where('requester_id', $user->id)->orWhere('recipient_id', $user->id)->count()
                : 0,
        ];

        $recentOrders = TicketPurchase::with('event')->where('user_id', $user->id)->latest()->take(8)->get();
        $recentPostcards = Schema::hasTable('postcards') ? Postcard::with('event')->where('user_id', $user->id)->latest()->take(6)->get() : collect();
        $recentTrends = Trend::with('event')->where('user_id', $user->id)->latest()->take(6)->get();

        return view('admin.user-detail', compact('user', 'stats', 'recentOrders', 'recentPostcards', 'recentTrends'));
    }

    public function updateUser(Request $request, User $user)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:120',
            'last_name' => 'nullable|string|max:120',
            'username' => 'nullable|string|max:60|unique:users,username,'.$user->id,
            'email' => 'required|email|max:255|unique:users,email,'.$user->id,
            'phone' => 'nullable|string|max:32',
            'bio' => 'nullable|string|max:1000',
            'attendance_visibility' => 'nullable|in:public,followers,private',
        ]);

        $user->fill($validated);
        $user->dm_privacy_mode = $request->boolean('dm_privacy_mode');
        $user->show_upcoming_events = $request->boolean('show_upcoming_events');
        $user->show_on_leaderboards = $request->boolean('show_on_leaderboards');

        // Prevent demoting yourself
        if ($user->id !== auth()->id()) {
            $user->is_admin = $request->boolean('is_admin');
        }

        if ($request->boolean('mark_email_verified') && ! $user->email_verified_at) {
            $user->email_verified_at = now();
        } elseif ($request->boolean('clear_email_verified')) {
            $user->email_verified_at = null;
        }

        $user->save();

        return back()->with('success', 'User profile and permissions updated.');
    }

    public function adjustUserTokens(Request $request, User $user)
    {
        $validated = $request->validate([
            'direction' => 'required|in:grant,deduct',
            'amount' => 'required|integer|min:1|max:1000000',
            'reason' => 'required|string|max:255',
        ]);

        $reason = '[Admin: '.auth()->user()->first_name.'] '.$validated['reason'];

        if ($validated['direction'] === 'grant') {
            RewardService::earn(
                $user,
                (int) $validated['amount'],
                $reason,
                null,
                'admin_grant_'.$user->id.'_'.now()->timestamp.'_'.random_int(100, 999),
                ['admin_id' => auth()->id()]
            );
        } else {
            RewardService::spend(
                $user,
                (int) $validated['amount'],
                $reason,
                null,
                'admin_deduct_'.$user->id.'_'.now()->timestamp.'_'.random_int(100, 999),
                ['admin_id' => auth()->id()]
            );
        }

        return back()->with('success', 'User reward balance updated.');
    }

    public function deleteUser(User $user)
    {
        if ($user->is_admin && $user->id === auth()->id()) {
            return back()->with('error', 'Cannot delete yourself.');
        }

        $user->delete();

        return redirect()->route('admin.users')->with('success', 'User deleted successfully.');
    }

    // =========================================================================
    // ORGANIZERS MANAGEMENT (Deep Settings, Verification, Team, Analytics)
    // =========================================================================
    public function organizers(Request $request)
    {
        $query = Organizer::with('user')->withCount(['events', 'followers', 'members', 'promoCodes']);

        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('business_name', 'like', "%{$s}%")
                    ->orWhere('business_email', 'like', "%{$s}%")
                    ->orWhere('contact_number', 'like', "%{$s}%");
            });
        }

        if ($request->filled('tier')) {
            $query->where('tier', $request->tier);
        }

        if ($request->filled('verified')) {
            $query->where('is_verified', $request->verified === '1');
        }

        $organizers = $query->latest()->paginate(15)->withQueryString();

        return view('admin.organizers', compact('organizers'));
    }

    public function verifyOrganizer(Organizer $organizer)
    {
        $organizer->update(['is_verified' => ! (bool) $organizer->is_verified]);

        return back()->with('success', $organizer->is_verified ? 'Organizer marked as verified.' : 'Organizer verification removed.');
    }

    public function editOrganizer(Organizer $organizer)
    {
        $organizer->load([
            'user',
            'members.user',
            'events' => fn ($q) => $q->withCount(['likes', 'tickets'])->latest()->take(20),
            'payoutRequests' => fn ($q) => $q->latest()->take(10),
            'promoCodes' => fn ($q) => $q->latest()->take(10),
        ])->loadCount(['events', 'followers', 'members', 'promoCodes']);

        $financials = [
            'total_earnings' => $organizer->getTotalEarnings(),
            'paid_out' => $organizer->getPaidOutAmount(),
            'available_balance' => $organizer->getAvailableBalance(),
            'pending_payouts' => $organizer->payoutRequests()->where('status', 'pending')->count(),
            'tickets_sold' => TicketPurchase::whereIn('event_id', $organizer->events()->pluck('id'))
                ->where('status', 'paid')
                ->sum('quantity'),
        ];

        return view('admin.edit-organizer', compact('organizer', 'financials'));
    }

    public function updateOrganizer(Request $request, Organizer $organizer)
    {
        $validated = $request->validate([
            'business_name' => 'required|string|max:255',
            'business_email' => 'required|email|max:255',
            'business_website' => 'nullable|string|max:255',
            'contact_email' => 'nullable|email|max:255',
            'contact_number' => 'nullable|string|max:32',
            'description' => 'nullable|string|max:5000',
            'tier' => 'required|in:free,pro,elite',
            'payout_frequency' => 'required|in:daily,weekly,monthly',
            'tax_id' => 'nullable|string|max:120',
            'payout_mobile_money_number' => 'nullable|string|max:60',
            'payout_bank_name' => 'nullable|string|max:150',
            'payout_account_number' => 'nullable|string|max:100',
            'payout_account_name' => 'nullable|string|max:150',
            'authorized_emails' => 'nullable|string|max:1000',
            'ticket_instructions' => 'nullable|string|max:2000',
            'facebook_url' => 'nullable|string|max:255',
            'instagram_url' => 'nullable|string|max:255',
            'twitter_url' => 'nullable|string|max:255',
            'linkedin_url' => 'nullable|string|max:255',
            'google_analytics_id' => 'nullable|string|max:120',
            'facebook_pixel_id' => 'nullable|string|max:120',
            'organizer_image' => 'nullable|image|max:4096',
            'ticket_custom_logo' => 'nullable|image|max:4096',
            'ticket_custom_background' => 'nullable|image|max:6144',
        ]);

        $validated['is_verified'] = $request->boolean('is_verified');
        $validated['show_logo_in_ticket'] = $request->boolean('show_logo_in_ticket');

        if ($request->hasFile('organizer_image')) {
            if ($organizer->organizer_image) {
                Storage::disk('public')->delete($organizer->organizer_image);
            }
            $validated['organizer_image'] = $request->file('organizer_image')->store('organizers', 'public');
        }

        if ($request->hasFile('ticket_custom_logo')) {
            if ($organizer->ticket_custom_logo) {
                Storage::disk('public')->delete($organizer->ticket_custom_logo);
            }
            $validated['ticket_custom_logo'] = $request->file('ticket_custom_logo')->store('organizers/tickets', 'public');
        }

        if ($request->hasFile('ticket_custom_background')) {
            if ($organizer->ticket_custom_background) {
                Storage::disk('public')->delete($organizer->ticket_custom_background);
            }
            $validated['ticket_custom_background'] = $request->file('ticket_custom_background')->store('organizers/tickets', 'public');
        }

        $organizer->update($validated);

        return back()->with('success', 'Organizer settings updated successfully.');
    }

    public function addOrganizerMember(Request $request, Organizer $organizer)
    {
        $request->validate([
            'email' => 'required|email',
            'role' => 'required|in:owner,editor,finance,support',
        ]);

        $memberUser = User::where('email', $request->email)->first();
        if (! $memberUser) {
            return back()->with('error', 'No user found with email '.$request->email);
        }

        $organizer->members()->updateOrCreate(
            ['user_id' => $memberUser->id],
            ['role' => $request->role]
        );

        return back()->with('success', 'Team member '.$memberUser->full_name.' added/updated as '.$request->role.'.');
    }

    public function updateOrganizerMember(Request $request, Organizer $organizer, OrganizerMember $member)
    {
        abort_unless((int) $member->organizer_id === (int) $organizer->id, 404);

        $request->validate([
            'role' => 'required|in:owner,editor,finance,support',
        ]);

        $member->update(['role' => $request->role]);

        return back()->with('success', 'Team member role updated.');
    }

    public function removeOrganizerMember(Organizer $organizer, OrganizerMember $member)
    {
        abort_unless((int) $member->organizer_id === (int) $organizer->id, 404);
        $member->delete();

        return back()->with('success', 'Team member removed.');
    }

    public function deleteOrganizer(Organizer $organizer)
    {
        $organizer->delete();

        return redirect()->route('admin.organizers')->with('success', 'Organizer deleted.');
    }

    // =========================================================================
    // EVENTS MANAGEMENT (View, Full Detail Control, Edit, Boost, Delete)
    // =========================================================================
    public function events(Request $request)
    {
        $query = Event::with('organizer')->withCount(['likes', 'comments', 'tickets']);

        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('event_name', 'like', "%{$s}%")
                    ->orWhere('venue', 'like', "%{$s}%")
                    ->orWhere('location', 'like', "%{$s}%")
                    ->orWhere('city', 'like', "%{$s}%");
            });
        }

        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        if ($request->filled('filter')) {
            if ($request->filter === 'upcoming') {
                $query->where('event_date', '>=', now()->toDateString());
            } elseif ($request->filter === 'past') {
                $query->where('event_date', '<', now()->toDateString());
            } elseif ($request->filter === 'boosted') {
                $query->where('is_boosted', true);
            }
        }

        $events = $query->latest()->paginate(20)->withQueryString();
        $categories = Event::whereNotNull('category')->distinct()->orderBy('category')->pluck('category');

        return view('admin.events', compact('events', 'categories'));
    }

    public function showEvent(Event $event)
    {
        $event->load([
            'organizer.user',
            'media',
            'pulseSetting',
            'community',
            'marketingCampaign',
        ])->loadCount(['likes', 'comments', 'shares', 'savedBy', 'tickets', 'trends']);

        $ticketsSold = TicketPurchase::where('event_id', $event->id)->where('status', 'paid')->sum('quantity');
        $grossRevenue = TicketPurchase::where('event_id', $event->id)->where('status', 'paid')->sum('total');
        $checkInsCount = Schema::hasTable('ticket_check_ins')
            ? \App\Models\TicketCheckIn::where('event_id', $event->id)->count()
            : 0;

        $comments = EventComment::with('user')->where('event_id', $event->id)->latest()->take(25)->get();
        $streams = Schema::hasTable('pulse_streams')
            ? PulseStream::with('user')->where('event_id', $event->id)->latest()->take(15)->get()
            : collect();
        $moments = Schema::hasTable('pulse_moments')
            ? PulseMoment::with('user')->where('event_id', $event->id)->latest()->take(15)->get()
            : collect();
        $challenges = Schema::hasTable('event_hype_challenges')
            ? EventHypeChallenge::withCount('entries')->where('event_id', $event->id)->latest()->get()
            : collect();
        $squadDrops = Schema::hasTable('event_squad_drops')
            ? EventSquadDrop::with('leader')->where('event_id', $event->id)->latest()->get()
            : collect();
        $flashDrops = Schema::hasTable('vibe_flash_drops')
            ? VibeFlashDrop::where('event_id', $event->id)->latest()->get()
            : collect();
        $crowdPrompts = Schema::hasTable('event_crowd_prompts')
            ? EventCrowdPrompt::with('user')->where('event_id', $event->id)->latest()->take(15)->get()
            : collect();

        return view('admin.event-detail', compact(
            'event',
            'ticketsSold',
            'grossRevenue',
            'checkInsCount',
            'comments',
            'streams',
            'moments',
            'challenges',
            'squadDrops',
            'flashDrops',
            'crowdPrompts'
        ));
    }

    public function editEvent(Event $event)
    {
        $event->load(['organizer', 'media']);
        $organizers = Organizer::orderBy('business_name')->get(['id', 'business_name', 'business_email']);

        return view('admin.event-edit', compact('event', 'organizers'));
    }

    public function updateEvent(Request $request, Event $event)
    {
        $validated = $request->validate([
            'event_name' => 'required|string|max:255',
            'category' => 'required|string|max:255',
            'organizer_id' => 'required|exists:organizers,id',
            'location' => 'required|string|max:255',
            'venue' => 'required|string|max:255',
            'city' => 'nullable|string|max:120',
            'country' => 'nullable|string|max:120',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'event_date' => 'required|date',
            'start_time' => 'required|string|max:20',
            'end_time' => 'nullable|string|max:20',
            'description' => 'nullable|string',
            'ticket_instructions' => 'nullable|string|max:2000',
            'regular_price' => 'nullable|integer|min:0',
            'regular_quantity' => 'nullable|integer|min:0',
            'vip_price' => 'nullable|integer|min:0',
            'vip_quantity' => 'nullable|integer|min:0',
            'vvip_price' => 'nullable|integer|min:0',
            'vvip_quantity' => 'nullable|integer|min:0',
            'boosted_until' => 'nullable|date',
            'event_image' => 'nullable|image|max:6144',
        ]);

        $validated['is_boosted'] = $request->boolean('is_boosted');
        if (! $validated['is_boosted']) {
            $validated['boosted_until'] = null;
        } elseif (! empty($validated['boosted_until'])) {
            $validated['boosted_until'] = Carbon::parse($validated['boosted_until']);
        }

        if ($request->hasFile('event_image')) {
            if ($event->event_image) {
                Storage::disk('public')->delete($event->event_image);
            }
            $validated['event_image'] = $request->file('event_image')->store('events', 'public');
        }

        $event->update($validated);

        return redirect()->route('admin.events.show', $event->id)->with('success', 'Event updated successfully.');
    }

    public function toggleEventBoost(Event $event)
    {
        $next = ! (bool) $event->is_boosted;
        $event->update([
            'is_boosted' => $next,
            'boosted_until' => $next ? now()->addDays(7) : null,
        ]);

        return back()->with('success', $next ? 'Event boosted for 7 days.' : 'Event boost removed.');
    }

    public function updateEventPulseSettings(Request $request, Event $event)
    {
        $validated = $request->validate([
            'status_override' => 'nullable|in:,upcoming,live,ended,archived',
            'broadcast_policy' => 'required|in:verified_attendees,ticket_holders,organizer_only,open',
            'moment_upload_policy' => 'required|in:verified_attendees,ticket_holders,organizer_only,open',
            'viewing_policy' => 'required|in:public,ticket_holders,verified_attendees',
            'max_concurrent_streams' => 'required|integer|min:1|max:50',
        ]);

        EventPulseSetting::updateOrCreate(
            ['event_id' => $event->id],
            [
                'is_enabled' => $request->boolean('is_enabled'),
                'status_override' => $validated['status_override'] ?: null,
                'broadcast_policy' => $validated['broadcast_policy'],
                'moment_upload_policy' => $validated['moment_upload_policy'],
                'viewing_policy' => $validated['viewing_policy'],
                'max_concurrent_streams' => $validated['max_concurrent_streams'],
                'allow_replays' => $request->boolean('allow_replays'),
                'archive_moments_visible' => $request->boolean('archive_moments_visible'),
                'require_age_confirmation' => $request->boolean('require_age_confirmation'),
            ]
        );

        return back()->with('success', 'Event PULSE settings updated.');
    }

    public function updateEventMarketingCampaign(Request $request, Event $event)
    {
        $validated = $request->validate([
            'commission_percent' => 'required|numeric|min:0|max:50',
            'commission_fixed_ugx' => 'required|numeric|min:0|max:1000000',
            'token_bonus_per_sale' => 'required|integer|min:0|max:10000',
            'milestone_sales_target' => 'nullable|integer|min:1|max:1000',
            'max_promoter_budget_ugx' => 'nullable|numeric|min:0',
            'clearing_policy' => 'required|in:instant,after_event,7_days',
        ]);

        EventMarketingCampaign::updateOrCreate(
            ['event_id' => $event->id],
            array_merge($validated, ['is_enabled' => $request->boolean('is_enabled')])
        );

        return back()->with('success', 'Event fan marketing campaign updated.');
    }

    public function deleteEventComment(EventComment $comment)
    {
        $comment->delete();

        return back()->with('success', 'Event comment deleted.');
    }

    public function deleteEvent(Event $event)
    {
        foreach ($event->media as $media) {
            Storage::disk('public')->delete($media->path);
            $media->delete();
        }
        if ($event->event_image) {
            Storage::disk('public')->delete($event->event_image);
        }
        $event->delete();

        return redirect()->route('admin.events')->with('success', 'Event deleted.');
    }

    // =========================================================================
    // FINANCE, FAQS, REVIEWS, TRENDS, PAYOUTS, PROMOS, PAYMENT FLAGS
    // =========================================================================
    public function finance()
    {
        $purchases = TicketPurchase::with(['user', 'event.organizer'])->latest()->paginate(15);
        if (Schema::hasColumn('ticket_purchases', 'total_base')) {
            $totalRevenue = TicketPurchase::selectRaw('sum(coalesce(total_base, total)) as total')->value('total') ?? 0;
        } else {
            $totalRevenue = TicketPurchase::sum('total') ?? 0;
        }
        $totalCommission = Schema::hasColumn('ticket_purchases', 'service_fee')
            ? TicketPurchase::where('status', 'paid')->sum('service_fee')
            : 0;

        return view('admin.finance', compact('purchases', 'totalRevenue', 'totalCommission'));
    }

    public function faqs()
    {
        $faqs = Faq::latest()->paginate(15);

        return view('admin.faqs', compact('faqs'));
    }

    public function storeFaq(Request $request)
    {
        $request->validate([
            'question' => 'required|string|max:500',
            'answer' => 'required|string|max:2000',
        ]);

        Faq::create([
            'question' => $request->question,
            'answer' => $request->answer,
            'user_id' => auth()->id(),
        ]);

        return back()->with('success', 'FAQ created successfully.');
    }

    public function updateFaq(Request $request, Faq $faq)
    {
        $request->validate([
            'question' => 'required|string|max:500',
            'answer' => 'required|string|max:2000',
        ]);

        $faq->update($request->only(['question', 'answer']));

        return back()->with('success', 'FAQ updated.');
    }

    public function deleteFaq(Faq $faq)
    {
        $faq->delete();

        return back()->with('success', 'FAQ deleted.');
    }

    public function reviews()
    {
        $reviews = Review::with(['user', 'event'])->latest()->paginate(20);

        return view('admin.reviews', compact('reviews'));
    }

    public function deleteReview(Review $review)
    {
        $review->delete();

        return back()->with('success', 'Review deleted.');
    }

    public function notifications()
    {
        $user = Auth::user();
        $notifications = $user->notifications()->latest()->get();

        return view('dashboard.notifications', compact('user', 'notifications'));
    }

    public function trends(Request $request)
    {
        $query = Trend::with(['user', 'event'])->withCount(['likes', 'comments']);
        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where('caption', 'like', "%{$s}%");
        }
        $trends = $query->latest()->paginate(20)->withQueryString();

        return view('admin.trends', compact('trends'));
    }

    public function updateTrend(Request $request, Trend $trend)
    {
        $validated = $request->validate([
            'caption' => 'nullable|string|max:2000',
            'is_editors_pick' => 'nullable|boolean',
        ]);

        $trend->update([
            'caption' => $validated['caption'] ?? $trend->caption,
            'is_editors_pick' => $request->has('is_editors_pick') ? $request->boolean('is_editors_pick') : $trend->is_editors_pick,
        ]);

        return back()->with('success', 'Trend updated.');
    }

    public function toggleEditorsPick(Trend $trend)
    {
        $trend->update([
            'is_editors_pick' => ! $trend->is_editors_pick,
        ]);

        return back()->with('success', 'Trend status updated.');
    }

    public function deleteTrend(Trend $trend)
    {
        $trend->delete();

        return back()->with('success', 'Trend deleted.');
    }

    public function payouts()
    {
        $requests = PayoutRequest::with('organizer')->latest()->paginate(20);

        return view('admin.payouts', compact('requests'));
    }

    public function updatePayoutStatus(Request $request, PayoutRequest $payout)
    {
        $request->validate([
            'status' => 'required|in:pending,processing,completed,rejected',
            'admin_note' => 'nullable|string|max:1000',
        ]);

        $payout->update([
            'status' => $request->status,
            'admin_note' => $request->admin_note,
            'processed_at' => now(),
        ]);

        return back()->with('success', 'Payout request updated.');
    }

    public function promos()
    {
        $promos = PromoCode::with(['organizer', 'event'])->latest()->paginate(30);

        return view('admin.promos', compact('promos'));
    }

    public function togglePromo(PromoCode $promo)
    {
        $promo->update(['status' => ! (bool) $promo->status]);

        return back()->with('success', $promo->status ? 'Promo code activated.' : 'Promo code disabled.');
    }

    public function deletePromo(PromoCode $promo)
    {
        $promo->delete();

        return back()->with('success', 'Promo code removed.');
    }

    public function paymentFlags()
    {
        $flags = Schema::hasTable('payment_flags')
            ? PaymentFlag::with(['purchase.user', 'purchase.event.organizer'])
                ->latest()
                ->paginate(20)
            : collect();

        return view('admin.payment-flags', compact('flags'));
    }

    public function updatePaymentFlag(Request $request, PaymentFlag $flag)
    {
        $request->validate([
            'status' => 'required|in:reviewed,cleared',
            'admin_notes' => 'nullable|string|max:2000',
        ]);

        $flag->update([
            'status' => $request->status,
            'admin_notes' => $request->admin_notes,
            'resolved_by' => auth()->id(),
            'resolved_at' => now(),
        ]);

        return back()->with('success', 'Payment flag updated.');
    }

    public function organizerAnalytics(Organizer $organizer)
    {
        return app(OrganizerAnalyticsController::class)->indexForAdmin($organizer);
    }
}
