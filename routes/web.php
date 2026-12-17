<?php

use App\Http\Controllers\Admin\MobileEcosystemAdminController;
use App\Http\Controllers\ReviewController;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\{
    AdminController,
    AuthController,
    ContactController,
    EventsController,
    LikeController,
    NewsletterController,
    OrganizerAnalyticsController,
    OrganizersController,
    SavedEventController,
    TrendsController,
    FaqController,
    HomeController,
    OrganizerFollowController,
    PaymentController,
    TicketController,
    UserController,
    DashboardController,
    ForgotPasswordController,
    SocialAuthController,
    VerificationController,
    FlutterwaveController,
    TierController,
    BoostController,
    PayoutController,
    WaitlistController,
    ExperienceController,
    OrganizerTeamController,
    TagController,
    DiscoveryController,
    GeocodeController,
};

// ADMIN DASHBOARD
Route::middleware(['auth', 'admin'])->prefix('admin')->group(function () {
    Route::get('/', [AdminController::class, 'index'])->name('admin.dashboard');

    // Users
    Route::get('/users', [AdminController::class, 'users'])->name('admin.users');
    Route::get('/users/{user}', [AdminController::class, 'showUser'])->name('admin.users.show');
    Route::put('/users/{user}', [AdminController::class, 'updateUser'])->name('admin.users.update');
    Route::post('/users/{user}/tokens', [AdminController::class, 'adjustUserTokens'])->name('admin.users.tokens');
    Route::delete('/users/{user}', [AdminController::class, 'deleteUser'])->name('admin.users.delete');

    // Organizers (Deep Settings, Verification, Team, Analytics)
    Route::get('/organizers', [AdminController::class, 'organizers'])->name('admin.organizers');
    Route::post('/organizers/{organizer}/verify', [AdminController::class, 'verifyOrganizer'])->name('admin.organizers.verify');
    Route::get('/organizers/{organizer}/edit', [AdminController::class, 'editOrganizer'])->name('admin.organizers.edit');
    Route::put('/organizers/{organizer}', [AdminController::class, 'updateOrganizer'])->name('admin.organizers.update');
    Route::get('/organizers/{organizer}/analytics', [AdminController::class, 'organizerAnalytics'])->name('admin.organizers.analytics');
    Route::post('/organizers/{organizer}/members', [AdminController::class, 'addOrganizerMember'])->name('admin.organizers.members.add');
    Route::put('/organizers/{organizer}/members/{member}', [AdminController::class, 'updateOrganizerMember'])->name('admin.organizers.members.update');
    Route::delete('/organizers/{organizer}/members/{member}', [AdminController::class, 'removeOrganizerMember'])->name('admin.organizers.members.remove');
    Route::delete('/organizers/{organizer}', [AdminController::class, 'deleteOrganizer'])->name('admin.organizers.delete');

    // Events (Full View, Edit, Boost, PULSE/Marketing Overrides, Delete)
    Route::get('/events', [AdminController::class, 'events'])->name('admin.events');
    Route::get('/events/{event}', [AdminController::class, 'showEvent'])->name('admin.events.show');
    Route::get('/events/{event}/edit', [AdminController::class, 'editEvent'])->name('admin.events.edit');
    Route::put('/events/{event}', [AdminController::class, 'updateEvent'])->name('admin.events.update');
    Route::post('/events/{event}/toggle-boost', [AdminController::class, 'toggleEventBoost'])->name('admin.events.toggle-boost');
    Route::put('/events/{event}/pulse-settings', [AdminController::class, 'updateEventPulseSettings'])->name('admin.events.pulse-settings');
    Route::put('/events/{event}/marketing-campaign', [AdminController::class, 'updateEventMarketingCampaign'])->name('admin.events.marketing-campaign');
    Route::delete('/event-comments/{comment}', [AdminController::class, 'deleteEventComment'])->name('admin.event-comments.delete');
    Route::delete('/events/{event}', [AdminController::class, 'deleteEvent'])->name('admin.events.delete');

    // Finance, Payouts, Promos, Payment Flags
    Route::get('/finance', [AdminController::class, 'finance'])->name('admin.finance');
    Route::get('/payouts', [AdminController::class, 'payouts'])->name('admin.payouts');
    Route::post('/payouts/{payout}/status', [AdminController::class, 'updatePayoutStatus'])->name('admin.payouts.update-status');
    Route::get('/promos', [AdminController::class, 'promos'])->name('admin.promos');
    Route::post('/promos/{promo}/toggle', [AdminController::class, 'togglePromo'])->name('admin.promos.toggle');
    Route::delete('/promos/{promo}', [AdminController::class, 'deletePromo'])->name('admin.promos.delete');
    Route::get('/payment-flags', [AdminController::class, 'paymentFlags'])->name('admin.payment-flags');
    Route::post('/payment-flags/{flag}', [AdminController::class, 'updatePaymentFlag'])->name('admin.payment-flags.update');

    // FAQs, Reviews, Trends
    Route::get('/faqs', [AdminController::class, 'faqs'])->name('admin.faqs');
    Route::post('/faqs', [AdminController::class, 'storeFaq'])->name('admin.faqs.store');
    Route::put('/faqs/{faq}', [AdminController::class, 'updateFaq'])->name('admin.faqs.update');
    Route::delete('/faqs/{faq}', [AdminController::class, 'deleteFaq'])->name('admin.faqs.delete');
    Route::get('/reviews', [AdminController::class, 'reviews'])->name('admin.reviews');
    Route::delete('/reviews/{review}', [AdminController::class, 'deleteReview'])->name('admin.reviews.delete');
    Route::get('/trends', [AdminController::class, 'trends'])->name('admin.trends');
    Route::put('/trends/{trend}', [AdminController::class, 'updateTrend'])->name('admin.trends.update');
    Route::post('/trends/{trend}/toggle-editors-pick', [AdminController::class, 'toggleEditorsPick'])->name('admin.trends.toggle-editors-pick');
    Route::delete('/trends/{trend}', [AdminController::class, 'deleteTrend'])->name('admin.trends.delete');

    // --- MOBILE ECOSYSTEM CONTROL CENTER ---
    // PULSE Live & Moments
    Route::get('/pulse', [MobileEcosystemAdminController::class, 'pulse'])->name('admin.pulse');
    Route::post('/pulse/streams/{stream}/terminate', [MobileEcosystemAdminController::class, 'terminateStream'])->name('admin.pulse.streams.terminate');
    Route::post('/pulse/streams/{stream}/flag', [MobileEcosystemAdminController::class, 'toggleStreamFlag'])->name('admin.pulse.streams.flag');
    Route::delete('/pulse/streams/{stream}', [MobileEcosystemAdminController::class, 'deleteStream'])->name('admin.pulse.streams.delete');
    Route::post('/pulse/moments/{moment}/moderate', [MobileEcosystemAdminController::class, 'moderateMoment'])->name('admin.pulse.moments.moderate');
    Route::delete('/pulse/moments/{moment}', [MobileEcosystemAdminController::class, 'deleteMoment'])->name('admin.pulse.moments.delete');
    Route::post('/pulse/reports/{report}/resolve', [MobileEcosystemAdminController::class, 'resolvePulseReport'])->name('admin.pulse.reports.resolve');

    // Social Hub (Postcards, Memories, Experiences)
    Route::get('/social', [MobileEcosystemAdminController::class, 'social'])->name('admin.social');
    Route::put('/social/postcards/{postcard}', [MobileEcosystemAdminController::class, 'updatePostcard'])->name('admin.social.postcards.update');
    Route::delete('/social/postcards/{postcard}', [MobileEcosystemAdminController::class, 'deletePostcard'])->name('admin.social.postcards.delete');
    Route::delete('/social/memories/{memory}', [MobileEcosystemAdminController::class, 'deleteMemory'])->name('admin.social.memories.delete');
    Route::delete('/social/experiences/{experience}', [MobileEcosystemAdminController::class, 'deleteExperience'])->name('admin.social.experiences.delete');

    // Communities, Messaging & Calls
    Route::get('/communities', [MobileEcosystemAdminController::class, 'communities'])->name('admin.communities');
    Route::put('/communities/{community}', [MobileEcosystemAdminController::class, 'updateCommunity'])->name('admin.communities.update');
    Route::delete('/communities/{community}', [MobileEcosystemAdminController::class, 'deleteCommunity'])->name('admin.communities.delete');
    Route::delete('/conversations/{conversation}', [MobileEcosystemAdminController::class, 'deleteConversation'])->name('admin.conversations.delete');
    Route::post('/calls/{call}/end', [MobileEcosystemAdminController::class, 'endCall'])->name('admin.calls.end');

    // Event Match
    Route::get('/matches', [MobileEcosystemAdminController::class, 'matches'])->name('admin.matches');
    Route::post('/matches/{match}/end', [MobileEcosystemAdminController::class, 'endMatch'])->name('admin.matches.end');
    Route::delete('/matches/{match}', [MobileEcosystemAdminController::class, 'deleteMatch'])->name('admin.matches.delete');
    Route::post('/match-requests/{matchRequest}/dismiss-report', [MobileEcosystemAdminController::class, 'dismissMatchReport'])->name('admin.match-requests.dismiss');
    Route::delete('/match-requests/{matchRequest}', [MobileEcosystemAdminController::class, 'deleteMatchRequest'])->name('admin.match-requests.delete');
    Route::post('/matching-groups/{group}/close', [MobileEcosystemAdminController::class, 'closeMatchingGroup'])->name('admin.matching-groups.close');
    Route::delete('/matching-groups/{group}', [MobileEcosystemAdminController::class, 'deleteMatchingGroup'])->name('admin.matching-groups.delete');

    // Places, Venue Claims & Daily Plans
    Route::get('/places', [MobileEcosystemAdminController::class, 'places'])->name('admin.places');
    Route::post('/places', [MobileEcosystemAdminController::class, 'storePlace'])->name('admin.places.store');
    Route::put('/places/{place}', [MobileEcosystemAdminController::class, 'updatePlace'])->name('admin.places.update');
    Route::delete('/places/{place}', [MobileEcosystemAdminController::class, 'deletePlace'])->name('admin.places.delete');
    Route::post('/venue-claims/{claim}/decide', [MobileEcosystemAdminController::class, 'decideVenueClaim'])->name('admin.venue-claims.decide');
    Route::delete('/venue-claims/{claim}', [MobileEcosystemAdminController::class, 'deleteVenueClaim'])->name('admin.venue-claims.delete');
    Route::post('/daily-plans/{plan}/toggle-hidden', [MobileEcosystemAdminController::class, 'toggleDailyPlanHidden'])->name('admin.daily-plans.toggle');
    Route::delete('/daily-plans/{plan}', [MobileEcosystemAdminController::class, 'deleteDailyPlan'])->name('admin.daily-plans.delete');

    // Wishlists, Ticket Gifts & Chip-In Pools
    Route::get('/wishlists', [MobileEcosystemAdminController::class, 'wishlists'])->name('admin.wishlists');
    Route::delete('/wishlists/items/{item}', [MobileEcosystemAdminController::class, 'deleteWishlistItem'])->name('admin.wishlists.items.delete');
    Route::post('/wishlists/pools/{pool}/status', [MobileEcosystemAdminController::class, 'updateWishlistPoolStatus'])->name('admin.wishlists.pools.status');
    Route::delete('/wishlists/pools/{pool}', [MobileEcosystemAdminController::class, 'deleteWishlistPool'])->name('admin.wishlists.pools.delete');

    // Fan Marketing, Promoter Payouts, Hype Challenges & Squad Drops
    Route::get('/marketing', [MobileEcosystemAdminController::class, 'marketing'])->name('admin.marketing');
    Route::post('/marketing/promoter-payouts/{payout}/decide', [MobileEcosystemAdminController::class, 'decidePromoterPayout'])->name('admin.marketing.payouts.decide');
    Route::put('/marketing/campaigns/{campaign}', [MobileEcosystemAdminController::class, 'updateMarketingCampaign'])->name('admin.marketing.campaigns.update');
    Route::post('/marketing/challenges/{challenge}/status', [MobileEcosystemAdminController::class, 'updateHypeChallengeStatus'])->name('admin.marketing.challenges.status');
    Route::delete('/marketing/challenges/{challenge}', [MobileEcosystemAdminController::class, 'deleteHypeChallenge'])->name('admin.marketing.challenges.delete');
    Route::delete('/marketing/squads/{squad}', [MobileEcosystemAdminController::class, 'deleteSquadDrop'])->name('admin.marketing.squads.delete');

    // Vibe Map & Live Engagement (Flash Drops, Vibe Polls, Crowd Prompts)
    Route::get('/engagement', [MobileEcosystemAdminController::class, 'engagement'])->name('admin.engagement');
    Route::post('/engagement/flash-drops', [MobileEcosystemAdminController::class, 'storeFlashDrop'])->name('admin.engagement.drops.store');
    Route::post('/engagement/flash-drops/{drop}/status', [MobileEcosystemAdminController::class, 'updateFlashDropStatus'])->name('admin.engagement.drops.status');
    Route::delete('/engagement/flash-drops/{drop}', [MobileEcosystemAdminController::class, 'deleteFlashDrop'])->name('admin.engagement.drops.delete');
    Route::post('/engagement/polls', [MobileEcosystemAdminController::class, 'storeVibePoll'])->name('admin.engagement.polls.store');
    Route::post('/engagement/polls/{poll}/toggle', [MobileEcosystemAdminController::class, 'closeVibePoll'])->name('admin.engagement.polls.toggle');
    Route::delete('/engagement/polls/{poll}', [MobileEcosystemAdminController::class, 'deleteVibePoll'])->name('admin.engagement.polls.delete');
    Route::delete('/engagement/prompts/{prompt}', [MobileEcosystemAdminController::class, 'deleteCrowdPrompt'])->name('admin.engagement.prompts.delete');

    // Rewards, Achievements, Ledger & Event Passport
    Route::get('/rewards', [MobileEcosystemAdminController::class, 'rewards'])->name('admin.rewards');
    Route::put('/rewards/rules/{rule}', [MobileEcosystemAdminController::class, 'updateRewardRule'])->name('admin.rewards.rules.update');
    Route::put('/rewards/achievements/{achievement}', [MobileEcosystemAdminController::class, 'updateAchievement'])->name('admin.rewards.achievements.update');
    Route::post('/rewards/ledger/{entry}/reverse', [MobileEcosystemAdminController::class, 'reverseLedgerEntry'])->name('admin.rewards.ledger.reverse');
    Route::delete('/rewards/stamps/{stamp}', [MobileEcosystemAdminController::class, 'deletePassportStamp'])->name('admin.rewards.stamps.delete');

    // Tickets & Transfers
    Route::get('/tickets', [MobileEcosystemAdminController::class, 'tickets'])->name('admin.tickets');
    Route::post('/tickets/{ticket}/toggle-checkin', [MobileEcosystemAdminController::class, 'toggleTicketCheckIn'])->name('admin.tickets.toggle-checkin');
    Route::delete('/tickets/{ticket}', [MobileEcosystemAdminController::class, 'deleteTicket'])->name('admin.tickets.delete');
    Route::post('/ticket-transfers/{transfer}/cancel', [MobileEcosystemAdminController::class, 'cancelTicketTransfer'])->name('admin.ticket-transfers.cancel');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/user/dashboard', [DashboardController::class, 'overview'])->name('user.dashboard.overview'); // A - sidebar
    Route::get('/dashboard/organizer/settings', [DashboardController::class, 'organizerSettings'])->name('organizer.settings');
    Route::post('/dashboard/organizer/settings', [DashboardController::class, 'updateOrganizerSettings'])->name('organizer.settings.update');
    Route::post('/dashboard/organizer/team', [OrganizerTeamController::class, 'add'])->name('organizer.team.add');
    Route::put('/dashboard/organizer/team/{member}', [OrganizerTeamController::class, 'updateRole'])->name('organizer.team.update');
    Route::delete('/dashboard/organizer/team/{member}', [OrganizerTeamController::class, 'remove'])->name('organizer.team.remove');
    // Organizer Analytics & Promotions
    Route::get('/organizer/analytics', [OrganizerAnalyticsController::class, 'index'])
        ->name('organizer.analytics');
    Route::post('/organizer/promo/store', [OrganizerAnalyticsController::class, 'storePromo'])->name('organizer.promo.store');
    Route::post('/organizer/promo/{promoCode}/toggle', [OrganizerAnalyticsController::class, 'togglePromo'])->name('organizer.promo.toggle');

    // Payout Requests
    Route::get('/organizer/payouts', [PayoutController::class, 'index'])->name('organizer.payouts');
    Route::post('/organizer/payouts/request', [PayoutController::class, 'store'])->name('organizer.payouts.request');
    Route::get('/dashboard/organizer/profile', [DashboardController::class, 'organizerProfile'])->name('user.dashboard.organizer-profile');
    Route::get('/user/dashboard/following', [DashboardController::class, 'following'])->name('user.dashboard.following');
    Route::get('/user/dashboard/followers', [DashboardController::class, 'followers'])->name('user.dashboard.followers');
    Route::get('/user/dashboard/profile', [DashboardController::class, 'profile'])->name('user.dashboard.profile'); // B - profile style
    Route::put('/user/dashboard/profile', [DashboardController::class, 'updateProfile'])->name('user.dashboard.updateProfile');
    Route::post('/user/dashboard/experiences', [ExperienceController::class, 'store'])->name('experiences.store');
    Route::delete('/user/dashboard/experiences/{postcard}', [ExperienceController::class, 'destroy'])->name('experiences.destroy');
    Route::post('/experiences/{postcard}/view', [ExperienceController::class, 'view'])->name('experiences.view');
    Route::get('/user/dashboard/events', [DashboardController::class, 'events'])->name('user.dashboard.events'); // C - cards grid
    Route::get('/user/dashboard/trends', [DashboardController::class, 'trends'])->name('user.dashboard.trends'); // C - cards grid
    Route::get('/user/dashboard/security', [DashboardController::class, 'security'])->name('user.dashboard.security');
    Route::put('/user/dashboard/security', [DashboardController::class, 'updatePassword'])->name('user.dashboard.updatePassword');
    Route::get('/user/dashboard/support', [DashboardController::class, 'support'])->name('user.dashboard.support');
    Route::get('/user/dashboard/notifications', [DashboardController::class, 'notifications'])->name('user.dashboard.notifications');
    Route::post('/dashboard/notifications/{notification}/read', [DashboardController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/dashboard/notifications/read-all', [DashboardController::class, 'markAllAsRead'])->name('notifications.readAll');
    Route::get('/user/dashboard/saved', [DashboardController::class, 'savedEvents'])->name('user.dashboard.saved');
    Route::get('/user/dashboard/calendar', [DashboardController::class, 'calendar'])->name('user.dashboard.calendar');

    // New Ticketing Features
    Route::get('/user/dashboard/tickets', [DashboardController::class, 'myTickets'])->name('user.dashboard.tickets');
    Route::get('/user/dashboard/orders', [DashboardController::class, 'myOrders'])->name('user.dashboard.orders');
    Route::get('user/dashboard/ticket/{ticket}', [DashboardController::class, 'viewTicket'])->name('dashboard.ticket.view');

    // Update Trend
    Route::put('/trends/{trend}', [TrendsController::class, 'update'])->name('trends.update');
    // Delete Trend
    Route::delete('/trends/{trend}', [TrendsController::class, 'destroy'])->name('trends.destroy');


    // Update Event
    Route::put('/events/{event}', [EventsController::class, 'update'])->name('events.update');
    // Delete Event
    Route::delete('/events/{event}', [EventsController::class, 'destroy'])->name('events.destroy');


    // Useful APIs used by the dashboard (like/follow/save)
    Route::post('/trend/{trend}/like', [DashboardController::class, 'toggleTrendLike'])->name('dashboard.trend.like');
    Route::post('/organizer/{organizer}/follow', [DashboardController::class, 'toggleOrganizerFollow'])->name('dashboard.organizer.follow');
    Route::post('/event/{event}/save', [DashboardController::class, 'toggleEventSave'])->name('dashboard.event.save');
    Route::post('/trend/share', [DashboardController::class, 'sharePost'])->name('dashboard.trend.share');

    // Real-Time Messaging (Dashboard Only)
    Route::get('/user/dashboard/messages', [\App\Http\Controllers\ChatController::class, 'index'])->name('user.dashboard.messages');
    Route::get('/user/dashboard/messages/recipients', [\App\Http\Controllers\ChatController::class, 'recipients'])->name('messages.recipients');
    Route::post('/user/dashboard/messages/conversations', [\App\Http\Controllers\ChatController::class, 'createConversation'])->name('messages.conversations.create');
    Route::get('/user/dashboard/messages/conversations/{conversation}/messages', [\App\Http\Controllers\ChatController::class, 'messages'])->name('messages.conversations.messages');
    Route::get('/user/dashboard/messages/conversations/{conversation}/info', [\App\Http\Controllers\ChatController::class, 'conversationInfo'])->name('messages.conversations.info');
    Route::post('/user/dashboard/messages/conversations/{conversation}/read', [\App\Http\Controllers\ChatController::class, 'markRead'])->name('messages.conversations.read');
    Route::post('/user/dashboard/messages/messages/{message}/delivered', [\App\Http\Controllers\ChatController::class, 'markDelivered'])->name('messages.delivered');
    Route::patch('/user/dashboard/messages/conversations/{conversation}/preferences', [\App\Http\Controllers\ChatController::class, 'updateConversationPreferences'])->name('messages.conversations.preferences');
    Route::post('/user/dashboard/messages/conversations/{conversation}/clear', [\App\Http\Controllers\ChatController::class, 'clearConversation'])->name('messages.conversations.clear');
    Route::delete('/user/dashboard/messages/conversations/{conversation}', [\App\Http\Controllers\ChatController::class, 'deleteConversation'])->name('messages.conversations.delete');
    Route::get('/user/dashboard/messages/attachments/{attachment}', [\App\Http\Controllers\ChatController::class, 'downloadAttachment'])->name('messages.attachments.download');
    Route::get('/user/dashboard/messages/attachments/{attachment}/view', [\App\Http\Controllers\ChatController::class, 'viewAttachment'])->name('messages.attachments.view');
    Route::post('/user/dashboard/messages/messages/{message}/reactions', [\App\Http\Controllers\ChatController::class, 'toggleReaction'])->name('messages.reactions.toggle');
    Route::post('/user/dashboard/messages/messages/{message}/report', [\App\Http\Controllers\ChatController::class, 'reportMessage'])->name('messages.report');
    Route::get('/user/dashboard/messages/events', [\App\Http\Controllers\ChatController::class, 'eventSearch'])->name('messages.events.search');
    Route::post('/user/dashboard/messages/events/{event}/broadcast', [\App\Http\Controllers\ChatController::class, 'broadcastToEvent'])->name('messages.events.broadcast');
    Route::post('/messages/{conversation}', [\App\Http\Controllers\ChatController::class, 'sendMessage'])->name('messages.send');
    Route::post('/messages/group/{event}', [\App\Http\Controllers\ChatController::class, 'joinGroup'])->name('messages.join-group');
    Route::post('/messages/users/{user}/block', [\App\Http\Controllers\ChatController::class, 'blockUser'])->name('messages.users.block');
    Route::delete('/messages/users/{user}/block', [\App\Http\Controllers\ChatController::class, 'unblockUser'])->name('messages.users.unblock');
    Route::post('/messages/users/{user}/report', [\App\Http\Controllers\ChatController::class, 'reportUser'])->name('messages.users.report');

    // Presence (online/offline)
    Route::post('/user/presence/ping', [\App\Http\Controllers\PresenceController::class, 'ping'])->name('presence.ping');
    Route::get('/user/presence/{user}', [\App\Http\Controllers\PresenceController::class, 'status'])->name('presence.status');
});

// 🏠 Public pages
Route::get('/', [HomeController::class, 'index'])->name('home');
Route::post('/site-reviews', [HomeController::class, 'store'])->middleware('auth')->name('site.reviews.store');


Route::get('/contact', [ContactController::class, 'index'])->name('contact');
Route::post('/contact', [ContactController::class, 'submit'])->name('contact.submit');

Route::get('/api/locations/autocomplete', [GeocodeController::class, 'autocomplete'])
    ->middleware('throttle:60,1')
    ->name('locations.autocomplete');

// 📧 Newsletter
Route::post('/newsletter/subscribe', [NewsletterController::class, 'subscribe'])->name('newsletter.subscribe');
Route::post('/newsletter/unsubscribe/{email}', [NewsletterController::class, 'unsubscribe'])->name('newsletter.unsubscribe');

// 🎤 Trends (public + protected create)
Route::get('/trends', [TrendsController::class, 'index'])->name('trends');
Route::post('/trends/{trend}/comment', [TrendsController::class, 'comment'])->middleware('auth')->name('trends.comment');
Route::get('/events/search', [TrendsController::class, 'search'])->name('events.search');

Route::middleware('auth')->group(function () {
    Route::post('/trends/comment/{comment}/like', [TrendsController::class, 'likeComment'])->name('trends.comment.like');
    Route::delete('/trends/comment/{comment}', [TrendsController::class, 'deleteComment'])->name('trends.comment.delete');
});


Route::middleware('auth')->group(function () {
    Route::get('/trends/create', [TrendsController::class, 'create'])->name('trends.create');
    Route::post('/trends', [TrendsController::class, 'store'])->name('trends.store');
    Route::post('/trends/{trend}/like', [TrendsController::class, 'toggleLike'])->name('trends.like');
});

Route::get('/trends/{trend}', [TrendsController::class, 'show'])->name('trends.show');

// 🎫 Events
Route::get('/events', [EventsController::class, 'index'])->name('events');
Route::get('/categories/{category}', [EventsController::class, 'categoryPage'])->name('categories.show');
Route::get('/events/by-date', [EventsController::class, 'eventsByDate'])->name('byDate');
Route::get('/by-date', [EventsController::class, 'byDate'])->name('events.byDate');

// 🔐 Protected event actions
Route::middleware('auth')->group(function () {
    Route::get('/events/create', [EventsController::class, 'create_event'])->name('events.create');
    Route::post('/events/store', [EventsController::class, 'store'])->name('events.store');
    Route::post('/events/{id}/like', [LikeController::class, 'toggle'])->name('events.like');
    Route::post('/events/{id}/save', [SavedEventController::class, 'toggle'])->name('events.save');
    Route::post('/events/{event}/comment', [EventsController::class, 'comment'])->name('events.comment');
    Route::post('/events/comment/{comment}/like', [EventsController::class, 'likeComment'])->name('events.comment.like');
    Route::delete('/events/comment/{comment}', [EventsController::class, 'deleteComment'])->name('events.comment.delete');

    // Organizer Tools
    Route::get('/dashboard/events/{event}/retargeting', [DashboardController::class, 'retargeting'])->name('organizer.retargeting');
    Route::post('/dashboard/events/{event}/send-offer', [DashboardController::class, 'sendOffer'])->name('organizer.sendOffer');
    Route::post('/dashboard/events/{event}/boost', [DashboardController::class, 'toggleBoost'])->name('organizer.boost');
    
    // Paid Boosting
    Route::get('/dashboard/events/{event}/boost/select', [BoostController::class, 'selectPlan'])->name('boost.select');
    Route::post('/dashboard/events/{event}/boost/init', [BoostController::class, 'initialize'])->name('boost.init');
    Route::get('/boost/callback', [BoostController::class, 'callback'])->name('boost.callback');
});

Route::get('/events/{id}', [EventsController::class, 'singleEvent'])->name('event.show');

// 👥 Organizers
Route::get('/organizers', [OrganizersController::class, 'index'])->name('organizers');
Route::get('/organizer/create', [OrganizersController::class, 'organizer_create'])->name('organizer.create');

// 🔐 Protected Organizer, Waitlist & Review actions
Route::middleware('auth')->group(function () {
    Route::post('/events/{event}/waitlist/join', [WaitlistController::class, 'join'])->name('waitlist.join');
    Route::post('/events/{event}/waitlist/leave', [WaitlistController::class, 'leave'])->name('waitlist.leave');
    Route::post('/organizer/store', [OrganizersController::class, 'store'])->name('organizer_store');
    Route::get('/organizer/signup', [OrganizersController::class, 'organizer_signup'])->name('organizer.signup');
    Route::post('/organizer/tier/buy', [TierController::class, 'buyTier'])->name('organizer.tier.buy');
    Route::get('/organizer/tier/callback', [TierController::class, 'callback'])->name('organizer.tier.callback');
    Route::post('/reviews', [ReviewController::class, 'store'])->name('reviews.store');
    Route::delete('/reviews/{review}', [ReviewController::class, 'destroy'])->name('reviews.destroy');
});

    Route::post('/organizer/{organizer}/follow', [OrganizerFollowController::class, 'toggleFollow'])
        ->middleware('auth')
        ->name('organizer.follow');

Route::get('/organizer/{id}', [OrganizersController::class, 'show'])->name('organizer.details');

Route::get('/discover', [DiscoveryController::class, 'index'])->name('discover');
Route::view('/terms', 'static.terms')->name('terms');
Route::view('/privacy', 'static.privacy')->name('privacy');
Route::view('/payment-policy', 'static.payment-policy')->name('payment-policy');

//User
Route::get('/user/{user}', [UserController::class, 'show'])->name('user.profile');
Route::get('/api/users/{user}/experiences', [ExperienceController::class, 'userExperiences'])->name('api.user.experiences');
Route::get('/u/{username}', [UserController::class, 'showByUsername'])->name('user.profile.username');
Route::middleware('auth')->group(function () {
    Route::post('/user/{user}/follow', [UserController::class, 'follow'])->name('user.follow');
    Route::delete('/user/{user}/unfollow', [UserController::class, 'unfollow'])->name('user.unfollow');
});

Route::get('/tags/{tag}', [TagController::class, 'show'])->name('tags.show');

// Flutterwave redirect callback must remain reachable from mobile in-app browsers
// (which lack a Laravel web session cookie); verification is enforced server-side via Flutterwave API.
Route::get('/flutterwave/callback', [FlutterwaveController::class, 'callback'])->name('flutterwave.callback');

Route::middleware(['auth', 'verified'])->group(function () {
    // Payment Related
    Route::get('/payment/{event}', [PaymentController::class, 'paymentPage'])->name('payment.page');
    Route::get('/payment/fx-quote', [PaymentController::class, 'fxQuote'])->name('payment.fx-quote');
    Route::post('/payment/process', [PaymentController::class, 'processPayment'])->name('payment.process');

    // Flutterwave Integration
    Route::post('/flutterwave/pay', [FlutterwaveController::class, 'initialize'])->name('flutterwave.pay');

    // Ticket Transfers
    Route::get('/ticket/transfer/accept/{token}', [TicketController::class, 'processTransfer'])->name('ticket.transfer.accept');
    Route::post('/ticket/transfer/confirm/{token}', [TicketController::class, 'confirmTransfer'])->name('ticket.transfer.confirm');
});

// 🔑 Authentication
Route::middleware('guest')->group(function () {
    Route::controller(AuthController::class)->group(function () {
        Route::get('/login', 'showLogin')->name('show.login');
        Route::post('/login', 'login')->name('login');
        Route::get('/signup', 'showSignup')->name('show.signup');
        Route::post('/signup', 'signup')->name('signup');
    });

    // Google Login
    Route::get('auth/google', [SocialAuthController::class, 'redirectToGoogle'])->name('google.login');
    Route::get('auth/google/callback', [SocialAuthController::class, 'handleGoogleCallback']);

    // Password Reset
    Route::get('forgot-password', [ForgotPasswordController::class, 'showLinkRequestForm'])->name('password.request');
    Route::post('forgot-password', [ForgotPasswordController::class, 'sendResetLinkEmail'])->name('password.email');
    Route::get('reset-password/{token}', [ForgotPasswordController::class, 'showResetForm'])->name('password.reset');
    Route::post('reset-password', [ForgotPasswordController::class, 'reset'])->name('password.update');
});

// Email Verification Routes (Needs Auth, but Notice can be hit when already logged in)
Route::get('/verify-email', [VerificationController::class, 'notice'])
    ->middleware('auth')
    ->name('verification.notice');

Route::get('/verify-email/{id}/{hash}', [VerificationController::class, 'verify'])
    ->middleware(['auth', 'signed'])
    ->name('verification.verify');

Route::post('/email/verification-notification', [VerificationController::class, 'resend'])
    ->middleware(['auth', 'throttle:6,1'])
    ->name('verification.send');

// Logout
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');


// Ticket Viewing & Downloading


// Ticket Viewing, Downloading & Transfer Initiation (authenticated owners only)
Route::middleware('auth')->group(function () {
    Route::get('/ticket/view/{purchase}', [TicketController::class, 'viewPurchase'])->name('ticket.view');
    Route::get('/ticket/{code}', [TicketController::class, 'show'])->name('ticket.show');
    Route::get('/ticket/{code}/download', [TicketController::class, 'download'])->name('ticket.download');
    Route::post('/ticket/{ticket}/transfer', [TicketController::class, 'transfer'])->name('ticket.transfer');
    Route::post('/ticket/transfer/{transfer}/cancel', [TicketController::class, 'cancelTransfer'])->name('ticket.transfer.cancel');
});

// Public trackable event referral & Squad Drop share landing (rich Open Graph previews + deep link)
Route::get('/e/{event}', [\App\Http\Controllers\ReferralLandingController::class, 'show'])->name('events.referral-landing');

// Public Wishlist Chip-In Pool share landing (rich Open Graph + deep link)
Route::get('/w/{uuid}', function (string $uuid) {
    $pool = \App\Models\WishlistGiftPool::with(['recipient', 'event'])
        ->where('uuid', $uuid)
        ->firstOrFail();
    $recipientName = $pool->recipient?->full_name ?: '@'.($pool->recipient?->username ?? 'a friend');
    $eventName = $pool->event?->event_name ?? 'Akavaako Event';
    $pct = $pool->target_amount > 0 ? min(100, (int) round(($pool->raised_amount / $pool->target_amount) * 100)) : 0;
    $remaining = max(0, (float) $pool->target_amount - (float) $pool->raised_amount);
    $deepLink = 'akavaako://wishlist/pool/'.$pool->id;

    return response(
        '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        .'<title>Chip in for '.e($recipientName).' — '.e($eventName).'</title>'
        .'<meta property="og:title" content="Chip in for '.e($recipientName).'\'s '.e($eventName).' ticket">'
        .'<meta property="og:description" content="'.e($pct.'% funded · '.$pool->currency.' '.number_format($remaining).' left to unlock!').'">'
        .'</head><body style="background:#05140C;color:#F9FAFB;font-family:system-ui,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px;text-align:center">'
        .'<div style="max-width:400px;width:100%;background:#0A2115;border:1px solid #FF8904;border-radius:20px;padding:24px">'
        .'<p style="color:#FF8904;font-size:12px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase;margin:0 0 8px">'.e($pool->occasion_label ?: 'WISHLIST CHIP-IN').'</p>'
        .'<h1 style="font-size:22px;margin:0 0 8px">'.e($recipientName).'\'s '.e($eventName).'</h1>'
        .'<p style="color:#CBD5E1;font-size:14px;margin:0 0 16px">'.e($pool->currency.' '.number_format((float) $pool->raised_amount).' of '.$pool->currency.' '.number_format((float) $pool->target_amount).' ('.$pct.'% funded)').'</p>'
        .'<div style="height:8px;background:#05140C;border-radius:999px;overflow:hidden;margin-bottom:20px"><div style="height:100%;width:'.$pct.'%;background:#05df72"></div></div>'
        .'<a href="'.e($deepLink).'" style="display:inline-block;padding:12px 24px;border-radius:999px;background:#FF8904;color:#05140C;font-weight:700;text-decoration:none">Chip In on Akavaako</a>'
        .'</div></body></html>',
        200,
        ['Content-Type' => 'text/html; charset=UTF-8']
    );
})->name('wishlist.pool.share');
