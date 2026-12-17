<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\ChatCallController;
use App\Http\Controllers\Api\V1\CommunityController;
use App\Http\Controllers\Api\V1\EngagementController;
use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\FeedSignalController;
use App\Http\Controllers\Api\V1\HashtagController;
use App\Http\Controllers\Api\V1\HypeChallengeController;
use App\Http\Controllers\Api\V1\MarketingController;
use App\Http\Controllers\Api\V1\MemoryController;
use App\Http\Controllers\Api\V1\DailyPlanController;
use App\Http\Controllers\Api\V1\MatchController;
use App\Http\Controllers\Api\V1\MatchConversationController;
use App\Http\Controllers\Api\V1\MatchingGroupController;
use App\Http\Controllers\Api\V1\MatchLocationController;
use App\Http\Controllers\Api\V1\PlaceController;
use App\Http\Controllers\Api\V1\MatchDecisionController;
use App\Http\Controllers\Api\V1\MatchRequestController;
use App\Http\Controllers\Api\V1\MessageController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrganizerController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PostController;
use App\Http\Controllers\Api\V1\PostInteractionController;
use App\Http\Controllers\Api\V1\PostcardController;
use App\Http\Controllers\Api\V1\PostcardInteractionController;
use App\Http\Controllers\Api\V1\PulseController;
use App\Http\Controllers\Api\V1\PulseMomentController;
use App\Http\Controllers\Api\V1\PulseStreamController;
use App\Http\Controllers\Api\V1\ReminderPreferenceController;
use App\Http\Controllers\Api\V1\RewardController;
use App\Http\Controllers\Api\V1\SquadDropController;
use App\Http\Controllers\Api\V1\TicketController;
use App\Http\Controllers\Api\V1\TrendController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\VibeMapController;
use App\Http\Controllers\Api\V1\WishlistController;
use App\Http\Controllers\Api\V1\ExperienceController;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Mobile REST API  (v1)
|--------------------------------------------------------------------------
|
| This is the second client-facing API for the React Native / Expo app.
| It runs alongside the web application and the admin dashboard, sharing the
| same business logic, models, and the same database.
|
| The existing web routes in routes/web.php are intentionally untouched.
|
| All responses follow a consistent envelope: { success, message, data, meta? }.
| Authenticated requests use:  Authorization: Bearer <token>
|
*/

// Global API rate limiting (applies to every /api/v1 request).
RateLimiter::for('api', function ($job) {
    return \Illuminate\Cache\RateLimiting\Limit::perMinute(60)
        ->by($job->user()?->id ?: $job->ip());
});

RateLimiter::for('auth', function ($job) {
    return \Illuminate\Cache\RateLimiting\Limit::perMinute(10)
        ->by($job->ip());
});

RateLimiter::for('password', function ($job) {
    return \Illuminate\Cache\RateLimiting\Limit::perMinute(5)
        ->by($job->ip());
});

RateLimiter::for('actions', function ($job) {
    return \Illuminate\Cache\RateLimiting\Limit::perMinute(30)
        ->by($job->user()?->id ?: $job->ip());
});

RateLimiter::for('pulse-chat', function ($job) {
    return \Illuminate\Cache\RateLimiting\Limit::perMinute(20)
        ->by($job->user()?->id ?: $job->ip());
});

RateLimiter::for('pulse-reactions', function ($job) {
    return \Illuminate\Cache\RateLimiting\Limit::perMinute(45)
        ->by($job->user()?->id ?: $job->ip());
});

Route::prefix('v1')->middleware(\App\Http\Middleware\UseSanctumGuard::class)->group(function () {

    // --- Public / unauthenticated routes ---
    Route::prefix('auth')->group(function () {
        Route::post('register', [AuthController::class, 'register'])
            ->middleware('throttle:auth');
        Route::post('login', [AuthController::class, 'login'])
            ->middleware('throttle:auth');
        Route::post('social/exchange', [AuthController::class, 'socialExchange'])
            ->middleware('throttle:auth');
        Route::post('social/{provider}', [AuthController::class, 'socialLogin'])
            ->whereIn('provider', ['google', 'facebook', 'apple'])
            ->middleware('throttle:auth');
        Route::get('social/{provider}/redirect', [AuthController::class, 'socialRedirect'])
            ->whereIn('provider', ['google', 'facebook', 'apple'])
            ->middleware('throttle:auth')
            ->name('api.v1.auth.social.redirect');
        Route::match(['get', 'post'], 'social/{provider}/callback', [AuthController::class, 'socialCallback'])
            ->whereIn('provider', ['google', 'facebook', 'apple'])
            ->name('api.v1.auth.social.callback');
        Route::post('password/email', [AuthController::class, 'sendPasswordResetLink'])
            ->middleware('throttle:password');
        Route::post('password/reset', [AuthController::class, 'resetPassword'])
            ->middleware('throttle:password');
    });

    // Flutterwave server-to-server webhook (verified via verif-hash header)
    Route::post('webhooks/flutterwave', [PaymentController::class, 'webhook'])
        ->middleware('throttle:api')
        ->name('api.v1.webhooks.flutterwave');

    // LiveKit server-to-server webhook (verified via signed Authorization JWT + body SHA-256)
    Route::post('webhooks/pulse/livekit', [PulseStreamController::class, 'livekitWebhook'])
        ->name('api.v1.webhooks.pulse.livekit');

    Route::middleware('throttle:api')->group(function () {
        Route::get('events', [EventController::class, 'index']);
        Route::get('events/{event}', [EventController::class, 'show']);
        Route::get('events/{event}/similar', [EventController::class, 'similar']);
        Route::get('events/{event}/comments', [EventController::class, 'comments']);
        Route::get('event-categories', [EventController::class, 'categories']);

        Route::get('organizers', [OrganizerController::class, 'index']);
        Route::get('organizers/{organizer}', [OrganizerController::class, 'show']);

        Route::get('trends', [TrendController::class, 'index']);
        Route::get('trends/{trend}', [TrendController::class, 'show']);
        Route::get('trends/{trend}/comments', [TrendController::class, 'comments']);

        // Postcards — the canonical social publishing system (formerly Posts + Experiences).
        Route::get('postcards', [PostcardController::class, 'index']);
        Route::get('postcards/{postcard}', [PostcardController::class, 'show']);
        Route::get('postcards/{postcard}/comments', [PostcardInteractionController::class, 'comments']);

        Route::get('hashtags', [HashtagController::class, 'index']);
        Route::get('hashtags/{tag}/feed', [HashtagController::class, 'feed']);

        Route::get('users/search', [UserController::class, 'search']);
        Route::get('users/suggested', [UserController::class, 'suggested'])->middleware('auth:sanctum');
        Route::get('users/{user}', [UserController::class, 'show']);
        Route::get('users/{user}/following', [UserController::class, 'following']);
        Route::get('users/{user}/followers', [UserController::class, 'followers']);
        Route::get('users/{user}/pulse-moments', [PulseController::class, 'userMoments']);
        Route::get('users/{user}/wishlist', [WishlistController::class, 'forUser']);

        // Akavaako PULSE — public/optional-auth event discovery & playback reads
        // (authorization for restricted events is enforced server-side inside each controller).
        Route::get('events/{event}/pulse', [PulseController::class, 'show']);
        Route::get('events/{event}/pulse/moments', [PulseMomentController::class, 'index']);
        Route::get('events/{event}/pulse/streams', [PulseStreamController::class, 'index']);
        Route::get('pulse/moments/{moment}', [PulseMomentController::class, 'show']);
        Route::get('pulse/moments/{moment}/comments', [PulseMomentController::class, 'comments']);
        Route::get('pulse/streams/{stream}/comments', [PulseStreamController::class, 'comments']);
        Route::post('pulse/streams/{stream}/join', [PulseStreamController::class, 'join']);
        Route::post('pulse/streams/{stream}/viewer-heartbeat', [PulseStreamController::class, 'viewerHeartbeat']);
        Route::post('pulse/streams/{stream}/leave', [PulseStreamController::class, 'leave']);

        // Fan-Powered Event Marketing — public discovery & click attribution
        Route::get('events/{event}/campaign', [MarketingController::class, 'showCampaign']);
        Route::post('marketing/attribute', [MarketingController::class, 'attribute']);
        Route::get('events/{event}/challenges', [HypeChallengeController::class, 'index']);
        Route::get('challenges/{challenge}/entries', [HypeChallengeController::class, 'entries']);
        Route::get('events/{event}/media-kit', [HypeChallengeController::class, 'mediaKitIndex']);
        Route::post('media-kit/{asset}/download', [HypeChallengeController::class, 'mediaKitDownload']);
        Route::get('events/{event}/squads', [SquadDropController::class, 'index']);
        Route::get('squads/{code}', [SquadDropController::class, 'show']);

        // Live Vibe Heat Map ("PULSE Map") — worldwide & local real-time activity radar
        Route::get('map/heatmap', [VibeMapController::class, 'heatmap']);
        Route::get('map/regions', [VibeMapController::class, 'regions']);

        // Living Retention Ecosystem — optional-auth discovery & recap reads
        Route::get('home/live-pulse', [EngagementController::class, 'homeLivePulse']);
        Route::get('users/{user}/passport', [EngagementController::class, 'userPassport']);
        Route::get('tastemakers/weekly', [EngagementController::class, 'weeklyTastemakers']);
        Route::get('events/{event}/aftermovie', [EngagementController::class, 'eventAftermovie']);
        Route::get('events/{event}/crowd-pulse', [EngagementController::class, 'listCrowdPrompts']);
        Route::get('vibe-polls', [EngagementController::class, 'listPolls']);
        Route::get('wishlist/pools', [EngagementController::class, 'listWishlistPools']);
    });

    // Signed media delivery for restricted PULSE event moments.
    Route::get('pulse/moments/{moment}/media', [PulseMomentController::class, 'media'])
        ->middleware(['signed', 'throttle:api'])
        ->name('api.v1.pulse.moments.media');

    // Message attachments: the grant is the short-lived signature (see MessageResource),
    // because RN media elements cannot send a bearer token. Participation is re-checked
    // in the controller against the viewer id pinned inside that signature.
    Route::get('messages/attachments/{attachment}', [MessageController::class, 'attachment'])
        ->middleware(['signed', 'throttle:api'])
        ->name('api.v1.message-attachments.content');

    // Event-specific matching media uses the same signed-grant pattern: the viewer id is
    // pinned in the signature and event eligibility is re-checked on every request.
    Route::get('match/media/{availability}', [MatchController::class, 'media'])
        ->middleware(['signed', 'throttle:api'])
        ->name('api.v1.match-media.content');
// --- Authenticated routes ---
    Route::middleware(['auth:sanctum', 'throttle:api', \App\Http\Middleware\TouchLastSeen::class])->group(function () {
        Route::prefix('auth')->group(function () {
            Route::post('logout', [AuthController::class, 'logout']);
            Route::get('me', [AuthController::class, 'me']);
            Route::post('email/verification-notification', [AuthController::class, 'resendVerification']);
            Route::get('email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
                ->middleware('signed')
                ->name('api.v1.verification.verify');
        });

        // Users
        Route::post('users/{user}/follow', [UserController::class, 'follow'])
            ->middleware('throttle:actions');
        Route::delete('users/{user}/follow', [UserController::class, 'unfollow'])
            ->middleware('throttle:actions');
        Route::delete('users/me/followers/{follower}', [UserController::class, 'removeFollower'])
            ->middleware('throttle:actions');
        Route::post('users/{user}/block', [UserController::class, 'block'])
            ->middleware('throttle:actions');
        Route::delete('users/{user}/block', [UserController::class, 'unblock'])
            ->middleware('throttle:actions');
        Route::put('users/{user}', [UserController::class, 'update']);
        Route::get('users/{user}/saved-events', [UserController::class, 'savedEvents']);

        // Contact discovery takes hashed numbers and stores nothing, but it is still an
        // enumeration surface, so it stays signed-in and rate limited.
        Route::post('users/match-contacts', [UserController::class, 'matchContacts'])
            ->middleware('throttle:actions');

        // Events
        Route::post('events', [EventController::class, 'store']);
        Route::put('events/{event}', [EventController::class, 'update']);
        Route::delete('events/{event}', [EventController::class, 'destroy']);
        Route::get('events/{event}/attendees', [EventController::class, 'attendees']);
        Route::get('events/{event}/friends-attending', [EventController::class, 'friendsAttending']);
        Route::post('events/{event}/like', [EventController::class, 'like'])
            ->middleware('throttle:actions');
        Route::post('events/{event}/save', [EventController::class, 'save'])
            ->middleware('throttle:actions');
        Route::post('events/{event}/share', [EventController::class, 'share'])
            ->middleware('throttle:actions');
        Route::post('events/{event}/comments', [EventController::class, 'comment'])
            ->middleware('throttle:actions');
        Route::delete('event-comments/{comment}', [EventController::class, 'deleteComment']);
        Route::post('event-comments/{comment}/like', [EventController::class, 'likeComment'])
            ->middleware('throttle:actions');
        Route::post('events/{event}/waitlist', [EventController::class, 'waitlistJoin'])
            ->middleware('throttle:actions');
        Route::delete('events/{event}/waitlist', [EventController::class, 'waitlistLeave']);

        // Organizers (Studio, Upgrade, Payouts, Promos, Team)
        Route::get('organizer', [OrganizerController::class, 'mine']);
        Route::post('organizer', [OrganizerController::class, 'upsert'])
            ->middleware('throttle:actions');
        Route::post('organizer/upgrade', [OrganizerController::class, 'upsert'])
            ->middleware('throttle:actions');
        Route::post('organizer/payouts', [OrganizerController::class, 'requestPayout'])
            ->middleware('throttle:actions');
        Route::post('organizer/promos', [OrganizerController::class, 'storePromo'])
            ->middleware('throttle:actions');
        Route::post('organizer/promos/{promo}/toggle', [OrganizerController::class, 'togglePromo'])
            ->middleware('throttle:actions');
        Route::delete('organizer/promos/{promo}', [OrganizerController::class, 'deletePromo']);
        Route::post('organizer/team', [OrganizerController::class, 'addTeamMember'])
            ->middleware('throttle:actions');
        Route::put('organizer/team/{member}', [OrganizerController::class, 'updateTeamMember']);
        Route::delete('organizer/team/{member}', [OrganizerController::class, 'removeTeamMember']);
        Route::post('organizers/{organizer}/follow', [OrganizerController::class, 'follow'])
            ->middleware('throttle:actions');

        // Trends
        Route::post('trends', [TrendController::class, 'store'])
            ->middleware('throttle:actions');
        Route::put('trends/{trend}', [TrendController::class, 'update']);
        Route::delete('trends/{trend}', [TrendController::class, 'destroy']);
        Route::post('trends/{trend}/like', [TrendController::class, 'like'])
            ->middleware('throttle:actions');
        Route::post('trends/{trend}/share', [TrendController::class, 'share'])
            ->middleware('throttle:actions');
        Route::post('trends/{trend}/save', [TrendController::class, 'save'])
            ->middleware('throttle:actions');
        Route::post('trends/{trend}/comments', [TrendController::class, 'comment'])
            ->middleware('throttle:actions');
        Route::delete('trend-comments/{comment}', [TrendController::class, 'deleteComment']);
        Route::post('trend-comments/{comment}/like', [TrendController::class, 'likeComment'])
            ->middleware('throttle:actions');

        // Tickets
        Route::get('tickets', [TicketController::class, 'index']);
        Route::get('tickets/{ticket}', [TicketController::class, 'show']);
        Route::get('tickets/{ticket}/download', [TicketController::class, 'download']);
        Route::post('tickets/{ticket}/transfer', [TicketController::class, 'transfer'])
            ->middleware('throttle:actions');
        Route::get('ticket-transfers', [TicketController::class, 'transfers']);
        Route::post('ticket-transfers/{transfer}/accept', [TicketController::class, 'acceptTransfer'])
            ->middleware('throttle:actions');
        Route::post('ticket-transfers/{transfer}/decline', [TicketController::class, 'declineTransfer'])
            ->middleware('throttle:actions');
        Route::delete('ticket-transfers/{transfer}', [TicketController::class, 'cancelTransfer']);

        // Payments
        Route::get('payments/quote', [PaymentController::class, 'quote']);
        Route::post('payments/initialize', [PaymentController::class, 'initialize'])
            ->middleware('throttle:actions');
        Route::get('payments/{purchase}', [PaymentController::class, 'status']);
        Route::post('payments/{purchase}/verify', [PaymentController::class, 'verify'])
            ->middleware('throttle:actions');

        // Rewards (Phase 4) — balance/reputation + checkout token quote
        Route::get('rewards/me', [RewardController::class, 'me']);
        Route::get('rewards/quote', [RewardController::class, 'quote']);
        Route::get('rewards/achievements', [RewardController::class, 'achievements']);
        Route::get('rewards/levels', [RewardController::class, 'levels']);
        Route::get('rewards/leaderboards', [RewardController::class, 'leaderboards']);
        Route::get('rewards/leaderboard', [RewardController::class, 'leaderboard']);
        Route::post('events/{event}/rewards/recognitions', [RewardController::class, 'organizerAward'])
            ->middleware('throttle:actions');
        Route::get('users/{user}/rewards', [RewardController::class, 'forUser']);
        Route::get('users/{user}/events', [UserController::class, 'events']);

        // Social posts — compatibility endpoints backed by Postcards
        Route::get('posts', [PostController::class, 'index']);
        Route::post('posts', [PostController::class, 'store'])
            ->middleware('throttle:actions');
        Route::get('posts/{postcard}', [PostController::class, 'show']);
        Route::delete('posts/{postcard}', [PostController::class, 'destroy']);
        Route::post('posts/{postcard}/like', [PostInteractionController::class, 'like'])
            ->middleware('throttle:actions');
        Route::get('posts/{postcard}/comments', [PostInteractionController::class, 'comments']);
        Route::post('posts/{postcard}/comments', [PostInteractionController::class, 'comment'])
            ->middleware('throttle:actions');
        Route::post('post-comments/{comment}/like', [PostInteractionController::class, 'likeComment'])
            ->middleware('throttle:actions');
        Route::delete('post-comments/{comment}', [PostInteractionController::class, 'deleteComment']);
        Route::post('posts/{postcard}/repost', [PostInteractionController::class, 'repost'])
            ->middleware('throttle:actions');
        Route::delete('posts/{postcard}/repost', [PostInteractionController::class, 'unrepost']);

        // Postcards — canonical write endpoints
        Route::post('postcards', [PostcardController::class, 'store'])
            ->middleware('throttle:actions');
        Route::put('postcards/{postcard}', [PostcardController::class, 'update']);
        Route::delete('postcards/{postcard}', [PostcardController::class, 'destroy']);
        Route::post('postcards/{postcard}/media', [PostcardController::class, 'addMedia'])
            ->middleware('throttle:actions');
        Route::delete('postcards/{postcard}/media/{media}', [PostcardController::class, 'removeMedia']);
        Route::post('postcards/{postcard}/like', [PostcardInteractionController::class, 'like'])
            ->middleware('throttle:actions');
        Route::post('postcards/{postcard}/comments', [PostcardInteractionController::class, 'comment'])
            ->middleware('throttle:actions');
        Route::post('postcard-comments/{comment}/like', [PostcardInteractionController::class, 'likeComment'])
            ->middleware('throttle:actions');
        Route::delete('postcard-comments/{comment}', [PostcardInteractionController::class, 'deleteComment']);
        Route::post('postcards/{postcard}/repost', [PostcardInteractionController::class, 'repost'])
            ->middleware('throttle:actions');
        Route::delete('postcards/{postcard}/repost', [PostcardInteractionController::class, 'unrepost']);
        Route::post('postcards/{postcard}/view', [PostcardInteractionController::class, 'view'])
            ->middleware('throttle:actions');
        Route::get('postcards/{postcard}/viewers', [PostcardInteractionController::class, 'viewers']);

        // Hashtag follow/unfollow
        Route::post('hashtags/{tag}/follow', [HashtagController::class, 'follow'])
            ->middleware('throttle:actions');
        Route::delete('hashtags/{tag}/follow', [HashtagController::class, 'unfollow'])
            ->middleware('throttle:actions');

        Route::get('users/{user}/memories', [MemoryController::class, 'profile']);

        // Durable Memories — owned records that outlive postcard expiry
        Route::get('memories', [MemoryController::class, 'index']);
        Route::get('memories/{memory}', [MemoryController::class, 'show']);
        Route::post('memories', [MemoryController::class, 'store'])
            ->middleware('throttle:actions');
        Route::put('memories/{memory}', [MemoryController::class, 'update']);
        Route::delete('memories/{memory}', [MemoryController::class, 'destroy']);
        Route::post('memories/{memory}/media', [MemoryController::class, 'addMedia'])
            ->middleware('throttle:actions');
        Route::delete('memories/{memory}/media/{media}', [MemoryController::class, 'removeMedia']);
        Route::post('memories/{memory}/postcards', [MemoryController::class, 'linkPostcards'])
            ->middleware('throttle:actions');
        Route::delete('memories/{memory}/postcards/{postcard}', [MemoryController::class, 'unlinkPostcard']);
        Route::post('memories/{memory}/collaborators', [MemoryController::class, 'addCollaborators'])
            ->middleware('throttle:actions');
        Route::delete('memories/{memory}/collaborators/{user}', [MemoryController::class, 'removeCollaborator']);
        Route::post('memories/{memory}/pin', [MemoryController::class, 'togglePin'])
            ->middleware('throttle:actions');
        Route::post('memories/{memory}/like', [MemoryController::class, 'like'])
            ->middleware('throttle:actions');
        Route::get('memories/{memory}/comments', [MemoryController::class, 'comments']);
        Route::post('memories/{memory}/comments', [MemoryController::class, 'comment'])
            ->middleware('throttle:actions');
        Route::delete('memory-comments/{comment}', [MemoryController::class, 'deleteComment']);
        Route::post('memories/{memory}/view', [MemoryController::class, 'view'])
            ->middleware('throttle:actions');
        Route::get('memories/{memory}/viewers', [MemoryController::class, 'viewers']);

        // My Day reminder preferences (scheduling stays on-device)
        Route::get('my-day/reminders', [ReminderPreferenceController::class, 'show']);
        Route::put('my-day/reminders', [ReminderPreferenceController::class, 'update']);

        // Attendance verification — the gate every Event Matching endpoint checks.
        Route::post('events/{event}/check-in', [AttendanceController::class, 'checkIn'])
            ->middleware('throttle:actions');
        Route::get('events/{event}/attendance', [AttendanceController::class, 'index']);
        Route::get('me/attendance', [AttendanceController::class, 'mine']);

        // Event Match — opt-in availability, discovery, approve-first requests
        Route::post('events/{event}/match/availability', [MatchController::class, 'setAvailability'])
            ->middleware('throttle:actions');
        Route::delete('events/{event}/match/availability', [MatchController::class, 'leave']);
        Route::get('events/{event}/match/browse', [MatchController::class, 'browse']);
        Route::get('events/{event}/match/me', [MatchController::class, 'me']);
        Route::post('events/{event}/match/media', [MatchController::class, 'captureMedia'])
            ->middleware('throttle:actions');
        Route::get('events/{event}/match/discover', [MatchController::class, 'discover']);
        Route::post('events/{event}/match/swipe', [MatchController::class, 'swipe'])
            ->middleware('throttle:actions');

        // Matching preferences and the interest vocabulary the onboarding chips use.
        Route::get('match/preferences', [MatchController::class, 'preferences']);
        Route::put('match/preferences', [MatchController::class, 'updatePreferences']);

        // Group matching
        Route::post('events/{event}/match/groups', [MatchingGroupController::class, 'store'])
            ->middleware('throttle:actions');
        Route::get('events/{event}/match/groups', [MatchingGroupController::class, 'index']);
        Route::get('match/groups/mine', [MatchingGroupController::class, 'mine']);
        Route::get('match/groups/{group}', [MatchingGroupController::class, 'show']);
        Route::post('match/groups/{group}/join', [MatchingGroupController::class, 'join'])
            ->middleware('throttle:actions');
        Route::post('match/groups/{group}/consent', [MatchingGroupController::class, 'consent']);
        Route::post('match/groups/{group}/invitations', [MatchingGroupController::class, 'invite'])
            ->middleware('throttle:actions');
        Route::delete('match/groups/{group}/members/{user}', [MatchingGroupController::class, 'removeMember']);
        Route::post('match/group-invitations/{invitation}/respond', [MatchingGroupController::class, 'respond'])
            ->middleware('throttle:actions');

        // My Matches and the separate Match Chats inbox
        Route::get('match/matches', [MatchConversationController::class, 'index']);
        Route::get('match/conversations', [MatchConversationController::class, 'conversations']);
        Route::get('match/matches/{match}', [MatchConversationController::class, 'show']);
        Route::post('match/matches/{match}/confirm', [MatchConversationController::class, 'confirm'])
            ->middleware('throttle:actions');
        Route::post('match/matches/{match}/end', [MatchConversationController::class, 'end'])
            ->middleware('throttle:actions');
        Route::put('match/matches/{match}/meeting-point', [MatchConversationController::class, 'meetingPoint']);

        // Meetup tracker — consent is separate from matching
        Route::get('match/matches/{match}/location', [MatchLocationController::class, 'show']);
        Route::post('match/matches/{match}/location', [MatchLocationController::class, 'update'])
            ->middleware('throttle:actions');
        Route::post('match/matches/{match}/location/request', [MatchLocationController::class, 'request'])
            ->middleware('throttle:actions');
        Route::post('match/matches/{match}/location/accept', [MatchLocationController::class, 'accept'])
            ->middleware('throttle:actions');
        Route::post('match/matches/{match}/location/pause', [MatchLocationController::class, 'pause']);
        Route::post('match/matches/{match}/location/stop', [MatchLocationController::class, 'stop']);

        Route::post('events/{event}/match/requests', [MatchRequestController::class, 'send'])
            ->middleware('throttle:actions');
        Route::get('match/requests/incoming', [MatchRequestController::class, 'incoming']);
        Route::get('match/requests/outgoing', [MatchRequestController::class, 'outgoing']);
        Route::post('match/requests/{matchRequest}/decide', [MatchDecisionController::class, 'decide'])
            ->middleware('throttle:actions');
        Route::post('match/requests/{matchRequest}/cancel', [MatchDecisionController::class, 'cancel']);
        Route::post('match/requests/{matchRequest}/report', [MatchDecisionController::class, 'report'])
            ->middleware('throttle:actions');

        // Places, daily plans, venue claims
        Route::get('places', [PlaceController::class, 'index']);
        Route::get('places/{place}', [PlaceController::class, 'show']);
        Route::get('places/{place}/posts', [PlaceController::class, 'posts']);
        Route::post('places/{place}/claim', [PlaceController::class, 'claim'])
            ->middleware('throttle:actions');
        Route::get('daily-plans', [DailyPlanController::class, 'index']);
        Route::post('daily-plans', [DailyPlanController::class, 'store'])
            ->middleware('throttle:actions');
        Route::put('daily-plans/{dailyPlan}', [DailyPlanController::class, 'update']);
        Route::delete('daily-plans/{dailyPlan}', [DailyPlanController::class, 'destroy']);
        Route::post('daily-plans/reorder', [DailyPlanController::class, 'reorder'])
            ->middleware('throttle:actions');
        Route::get('daily-plans/{dailyPlan}', [DailyPlanController::class, 'show']);
        Route::post('daily-plans/{dailyPlan}/invitations', [DailyPlanController::class, 'invite'])
            ->middleware('throttle:actions');
        Route::get('daily-plans/{dailyPlan}/invitations', [DailyPlanController::class, 'invitations']);
        Route::post('daily-plan-invitations/{invitation}/respond', [DailyPlanController::class, 'respond'])
            ->middleware('throttle:actions');
        Route::delete('daily-plan-invitations/{invitation}', [DailyPlanController::class, 'revoke']);

        // Notifications
        Route::get('notifications', [NotificationController::class, 'index']);
        Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('notifications/device-token', [NotificationController::class, 'registerDeviceToken']);
        Route::get('notifications/{notification}', [NotificationController::class, 'show']);
        Route::post('notifications/{notification}/read', [NotificationController::class, 'markAsRead']);
        Route::post('notifications/read-all', [NotificationController::class, 'markAllAsRead']);
        Route::delete('notifications/{notification}', [NotificationController::class, 'destroy']);

        // Event communities — ticket-backed, voluntary membership over the event group thread
        Route::get('communities', [CommunityController::class, 'index']);
        Route::get('events/{event}/community', [CommunityController::class, 'forEvent']);
        Route::post('events/{event}/community/join', [CommunityController::class, 'join'])
            ->middleware('throttle:actions');
        Route::delete('events/{event}/community/leave', [CommunityController::class, 'leave']);
        Route::get('events/{event}/community/members', [CommunityController::class, 'members']);
        Route::put('events/{event}/community/settings', [CommunityController::class, 'updateSettings']);
        Route::post('events/{event}/community/mute', [CommunityController::class, 'mute'])
            ->middleware('throttle:actions');
        Route::post('events/{event}/community/members/{user}/remove', [CommunityController::class, 'removeMember'])
            ->middleware('throttle:actions');
        Route::post('events/{event}/community/members/{user}/ban', [CommunityController::class, 'banMember'])
            ->middleware('throttle:actions');
        Route::delete('events/{event}/community/members/{user}/ban', [CommunityController::class, 'unbanMember']);
        Route::delete('events/{event}/community/messages/{message}', [CommunityController::class, 'removeMessage']);
        Route::get('events/{event}/community/reports', [CommunityController::class, 'reports']);
        Route::post('events/{event}/community/reports/{report}/dismiss', [CommunityController::class, 'dismissReport']);

        // Messaging
        Route::get('conversations', [MessageController::class, 'conversations']);
        Route::post('conversations', [MessageController::class, 'createConversation'])
            ->middleware('throttle:actions');
        Route::get('conversations/{conversation}', [MessageController::class, 'conversationInfo']);
        Route::post('conversations/{conversation}/read', [MessageController::class, 'markRead']);
        Route::post('conversations/{conversation}/delivered', [MessageController::class, 'markDelivered'])
            ->middleware('throttle:actions');
        Route::post('conversations/{conversation}/block', [MessageController::class, 'blockConversation'])
            ->middleware('throttle:actions');
        Route::get('conversations/{conversation}/messages', [MessageController::class, 'messages']);
        Route::post('conversations/{conversation}/messages', [MessageController::class, 'sendMessage'])
            ->middleware('throttle:actions');
        Route::post('messages/{message}/react', [MessageController::class, 'react'])
            ->middleware('throttle:actions');
        Route::delete('messages/{message}', [MessageController::class, 'destroy'])
            ->middleware('throttle:actions');
        Route::post('messages/{message}/report', [MessageController::class, 'reportMessage'])
            ->middleware('throttle:actions');

        // In-Chat Voice & Video Calling (LiveKit WebRTC + Reverb signaling)
        Route::post('conversations/{conversation}/calls', [ChatCallController::class, 'initiate'])
            ->middleware('throttle:actions');
        Route::get('calls/incoming', [ChatCallController::class, 'incoming']);
        Route::get('calls/{call}', [ChatCallController::class, 'show']);
        Route::post('calls/{call}/accept', [ChatCallController::class, 'accept']);
        Route::post('calls/{call}/decline', [ChatCallController::class, 'decline']);
        Route::post('calls/{call}/invite', [ChatCallController::class, 'invite'])
            ->middleware('throttle:actions');
        Route::post('calls/{call}/end', [ChatCallController::class, 'end']);

        // Personalized Feed Telemetry (impressions, dwell, watch completion, skips, not-interested)
        Route::post('feed/signals', [FeedSignalController::class, 'store'])
            ->middleware('throttle:api');

        // Experiences (WhatsApp Status-style stories)
        Route::get('experiences', [ExperienceController::class, 'index']);
        Route::post('experiences', [ExperienceController::class, 'store'])->middleware('throttle:actions');
        Route::post('experiences/{experience}/view', [ExperienceController::class, 'view'])->middleware('throttle:actions');
        Route::post('experiences/{experience}/react', [ExperienceController::class, 'react'])->middleware('throttle:actions');

        // Akavaako PULSE — live event moments, multi-user livestreaming & moderation
        Route::put('events/{event}/pulse/settings', [PulseController::class, 'updateSettings']);
        Route::get('events/{event}/pulse/reports', [PulseController::class, 'reports']);
        Route::post('pulse/reports/{report}/resolve', [PulseController::class, 'resolveReport'])
            ->middleware('throttle:actions');

        // PULSE Event Moments
        Route::post('events/{event}/pulse/moments', [PulseMomentController::class, 'store'])
            ->middleware('throttle:actions');
        Route::delete('pulse/moments/{moment}', [PulseMomentController::class, 'destroy']);
        Route::post('pulse/moments/{moment}/react', [PulseMomentController::class, 'react'])
            ->middleware('throttle:pulse-reactions');
        Route::post('pulse/moments/{moment}/comments', [PulseMomentController::class, 'comment'])
            ->middleware('throttle:pulse-chat');
        Route::delete('pulse/moment-comments/{comment}', [PulseMomentController::class, 'deleteComment']);
        Route::post('pulse/moments/{moment}/share', [PulseMomentController::class, 'share'])
            ->middleware('throttle:actions');
        Route::post('pulse/moments/{moment}/report', [PulseMomentController::class, 'report'])
            ->middleware('throttle:actions');
        Route::post('pulse/moments/{moment}/promote-trend', [PulseMomentController::class, 'promoteToTrend'])
            ->middleware('throttle:actions');

        // PULSE Multi-User Livestreams
        Route::post('events/{event}/pulse/streams', [PulseStreamController::class, 'store'])
            ->middleware('throttle:actions');
        Route::post('pulse/streams/{stream}/go-live', [PulseStreamController::class, 'goLive']);
        Route::post('pulse/streams/{stream}/heartbeat', [PulseStreamController::class, 'heartbeat']);
        Route::post('pulse/streams/{stream}/end', [PulseStreamController::class, 'end']);
        Route::post('pulse/streams/{stream}/fail', [PulseStreamController::class, 'fail']);
        Route::post('pulse/streams/{stream}/comments', [PulseStreamController::class, 'comment'])
            ->middleware('throttle:pulse-chat');
        Route::delete('pulse/stream-comments/{comment}', [PulseStreamController::class, 'deleteComment']);
        Route::post('pulse/streams/{stream}/reactions', [PulseStreamController::class, 'react'])
            ->middleware('throttle:pulse-reactions');
        Route::post('pulse/streams/{stream}/share', [PulseStreamController::class, 'share'])
            ->middleware('throttle:actions');
        Route::post('pulse/streams/{stream}/report', [PulseStreamController::class, 'report'])
            ->middleware('throttle:actions');
        Route::post('pulse/streams/{stream}/terminate', [PulseStreamController::class, 'terminate'])
            ->middleware('throttle:actions');

        // Event Wish List & Direct Friend Ticket Gifting
        Route::get('wishlist', [WishlistController::class, 'index']);
        Route::post('wishlist', [WishlistController::class, 'store'])
            ->middleware('throttle:actions');
        Route::put('wishlist/{item}', [WishlistController::class, 'update']);
        Route::delete('wishlist/{item}', [WishlistController::class, 'destroy']);
        Route::get('wishlist/friends', [WishlistController::class, 'friends']);
        Route::get('events/{event}/wishlist-friends', [WishlistController::class, 'friendsForEvent']);
        Route::get('wishlist/gifts', [WishlistController::class, 'gifts']);
        Route::post('wishlist/gifts/quote', [WishlistController::class, 'quoteGift']);
        Route::post('wishlist/gifts/checkout', [WishlistController::class, 'checkoutGift'])
            ->middleware('throttle:actions');
        Route::get('wishlist/gifts/{giftOrder}', [WishlistController::class, 'showGift']);
        Route::post('wishlist/gifts/{giftOrder}/verify', [WishlistController::class, 'verifyGift'])
            ->middleware('throttle:actions');
        Route::post('wishlist/gifts/{giftOrder}/thank', [WishlistController::class, 'thankGift'])
            ->middleware('throttle:actions');

        // Fan-Powered Event Marketing Engine (Attribution, Creator Cash Wallet, Hype Challenges, Media Kits, Squad Drops)
        Route::put('events/{event}/campaign', [MarketingController::class, 'updateCampaign']);
        Route::get('events/{event}/marketing/analytics', [MarketingController::class, 'organizerAnalytics']);
        Route::post('events/{event}/marketing/reward-fan', [MarketingController::class, 'organizerRewardFan'])
            ->middleware('throttle:actions');
        Route::post('events/{event}/marketing/wishlist-flash-offer', [MarketingController::class, 'sendWishlistFlashOffer'])
            ->middleware('throttle:actions');

        Route::get('promoter/dashboard', [MarketingController::class, 'promoterDashboard']);
        Route::get('promoter/ledger', [MarketingController::class, 'promoterLedger']);
        Route::get('promoter/payouts', [MarketingController::class, 'promoterPayouts']);
        Route::post('promoter/payouts', [MarketingController::class, 'requestPayout'])
            ->middleware('throttle:actions');
        Route::post('promoter/convert-tokens', [MarketingController::class, 'convertToTokens'])
            ->middleware('throttle:actions');
        Route::get('admin/promoter-payouts', [MarketingController::class, 'adminPayouts']);
        Route::post('admin/promoter-payouts/{payout}/decide', [MarketingController::class, 'adminDecidePayout'])
            ->middleware('throttle:actions');

        // Pre-Event Hype Challenges & Official Event Media Kits
        Route::post('events/{event}/challenges', [HypeChallengeController::class, 'store'])
            ->middleware('throttle:actions');
        Route::put('challenges/{challenge}', [HypeChallengeController::class, 'update']);
        Route::delete('challenges/{challenge}', [HypeChallengeController::class, 'destroy']);
        Route::post('challenges/{challenge}/enter', [HypeChallengeController::class, 'enter'])
            ->middleware('throttle:actions');
        Route::post('challenges/{challenge}/winners', [HypeChallengeController::class, 'awardWinner'])
            ->middleware('throttle:actions');
        Route::post('events/{event}/media-kit', [HypeChallengeController::class, 'mediaKitStore'])
            ->middleware('throttle:actions');
        Route::delete('media-kit/{asset}', [HypeChallengeController::class, 'mediaKitDestroy']);

        // Squad / Group Ticket Drops
        Route::post('events/{event}/squads', [SquadDropController::class, 'store'])
            ->middleware('throttle:actions');
        Route::post('squads/{code}/join', [SquadDropController::class, 'join'])
            ->middleware('throttle:actions');
        Route::post('squads/{code}/chat', [SquadDropController::class, 'openChat'])
            ->middleware('throttle:actions');
        Route::post('squads/{code}/nudge', [SquadDropController::class, 'nudge'])
            ->middleware('throttle:actions');

        // Live Vibe Heat Map — opt-in anonymized presence radar ping & Flash Boost Drops
        Route::post('map/presence', [VibeMapController::class, 'presence'])
            ->middleware('throttle:actions');
        Route::delete('map/presence', [VibeMapController::class, 'clearPresence'])
            ->middleware('throttle:actions');
        Route::post('events/{event}/flash-drops', [EngagementController::class, 'createFlashDrop'])
            ->middleware('throttle:actions');
        Route::post('map/flash-drops/{drop}/claim', [EngagementController::class, 'claimFlashDrop'])
            ->middleware('throttle:actions');

        // Living Retention Ecosystem — Daily Polls, Wishlist Group Chip-In Pools, In-The-Crowd Icebreakers & Vibe Twins
        Route::post('vibe-polls', [EngagementController::class, 'createPoll'])
            ->middleware('throttle:actions');
        Route::post('vibe-polls/{poll}/vote', [EngagementController::class, 'votePoll'])
            ->middleware('throttle:actions');
        Route::post('wishlist/{item}/pool', [EngagementController::class, 'createWishlistPool'])
            ->middleware('throttle:actions');
        Route::get('wishlist/pools/{pool}', [EngagementController::class, 'showWishlistPool']);
        Route::post('wishlist/pools/{pool}/contribute', [EngagementController::class, 'contributeWishlistPool'])
            ->middleware('throttle:actions');
        Route::post('wishlist/pools/contributions/{contribution}/verify', [EngagementController::class, 'verifyPoolContribution'])
            ->middleware('throttle:actions');
        Route::post('wishlist/pools/{pool}/credit-wallet', [EngagementController::class, 'creditPoolToWallet'])
            ->middleware('throttle:actions');
        Route::post('events/{event}/crowd-prompts', [EngagementController::class, 'createCrowdPrompt'])
            ->middleware('throttle:actions');
        Route::post('crowd-prompts/{prompt}/react', [EngagementController::class, 'reactCrowdPrompt'])
            ->middleware('throttle:actions');
        Route::get('matches/vibe-twins', [EngagementController::class, 'vibeTwins']);
    });
});