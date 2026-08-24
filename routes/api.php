<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\MessageController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrganizerController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\TicketController;
use App\Http\Controllers\Api\V1\TrendController;
use App\Http\Controllers\Api\V1\UserController;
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

Route::prefix('v1')->group(function () {

    // --- Public / unauthenticated routes ---
    Route::prefix('auth')->group(function () {
        Route::post('register', [AuthController::class, 'register'])
            ->middleware('throttle:auth');
        Route::post('login', [AuthController::class, 'login'])
            ->middleware('throttle:auth');
        Route::post('password/email', [AuthController::class, 'sendPasswordResetLink'])
            ->middleware('throttle:password');
        Route::post('password/reset', [AuthController::class, 'resetPassword'])
            ->middleware('throttle:password');
    });

    Route::get('events', [EventController::class, 'index']);
    Route::get('events/{event}', [EventController::class, 'show']);
    Route::get('events/{event}/similar', [EventController::class, 'similar']);
    Route::get('event-categories', [EventController::class, 'categories']);

    Route::get('organizers', [OrganizerController::class, 'index']);
    Route::get('organizers/{organizer}', [OrganizerController::class, 'show']);

    Route::get('trends', [TrendController::class, 'index']);
    Route::get('trends/{trend}', [TrendController::class, 'show']);

    Route::get('users/{user}', [UserController::class, 'show']);
    Route::get('users/{user}/following', [UserController::class, 'following']);
    Route::get('users/{user}/followers', [UserController::class, 'followers']);
// --- Authenticated routes ---
    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        Route::prefix('auth')->group(function () {
            Route::post('logout', [AuthController::class, 'logout']);
            Route::get('me', [AuthController::class, 'me']);
            Route::post('email/verification-notification', [AuthController::class, 'resendVerification']);
            Route::get('email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail']);
        });

        // Users
        Route::post('users/{user}/follow', [UserController::class, 'follow'])
            ->middleware('throttle:actions');
        Route::delete('users/{user}/follow', [UserController::class, 'unfollow'])
            ->middleware('throttle:actions');
        Route::put('users/{user}', [UserController::class, 'update']);
        Route::get('users/{user}/saved-events', [UserController::class, 'savedEvents']);

        // Events
        Route::post('events', [EventController::class, 'store']);
        Route::put('events/{event}', [EventController::class, 'update']);
        Route::delete('events/{event}', [EventController::class, 'destroy']);
        Route::post('events/{event}/like', [EventController::class, 'like'])
            ->middleware('throttle:actions');
        Route::post('events/{event}/save', [EventController::class, 'save'])
            ->middleware('throttle:actions');
        Route::get('events/{event}/comments', [EventController::class, 'comments']);
        Route::post('events/{event}/comments', [EventController::class, 'comment'])
            ->middleware('throttle:actions');
        Route::delete('event-comments/{comment}', [EventController::class, 'deleteComment']);
        Route::post('events/{event}/waitlist', [EventController::class, 'waitlistJoin'])
            ->middleware('throttle:actions');
        Route::delete('events/{event}/waitlist', [EventController::class, 'waitlistLeave']);

        // Organizers
        Route::post('organizers/{organizer}/follow', [OrganizerController::class, 'follow'])
            ->middleware('throttle:actions');

        // Trends
        Route::post('trends', [TrendController::class, 'store'])
            ->middleware('throttle:actions');
        Route::delete('trends/{trend}', [TrendController::class, 'destroy']);
        Route::post('trends/{trend}/like', [TrendController::class, 'like'])
            ->middleware('throttle:actions');
        Route::get('trends/{trend}/comments', [TrendController::class, 'comments']);
        Route::post('trends/{trend}/comments', [TrendController::class, 'comment'])
            ->middleware('throttle:actions');
        Route::delete('trend-comments/{comment}', [TrendController::class, 'deleteComment']);

        // Tickets
        Route::get('tickets', [TicketController::class, 'index']);
        Route::get('tickets/{ticket}', [TicketController::class, 'show']);
        Route::get('tickets/{ticket}/download', [TicketController::class, 'download']);
        Route::post('tickets/{ticket}/transfer', [TicketController::class, 'transfer'])
            ->middleware('throttle:actions');
        Route::delete('ticket-transfers/{transfer}', [TicketController::class, 'cancelTransfer']);

        // Payments
        Route::get('payments/quote', [PaymentController::class, 'quote']);
        Route::post('payments/initialize', [PaymentController::class, 'initialize'])
            ->middleware('throttle:actions');
        Route::get('payments/{purchase}', [PaymentController::class, 'status']);
        Route::post('payments/{purchase}/verify', [PaymentController::class, 'verify'])
            ->middleware('throttle:actions');

        // Notifications
        Route::get('notifications', [NotificationController::class, 'index']);
        Route::get('notifications/{notification}', [NotificationController::class, 'show']);
        Route::post('notifications/{notification}/read', [NotificationController::class, 'markAsRead']);
        Route::post('notifications/read-all', [NotificationController::class, 'markAllAsRead']);

        // Messaging
        Route::get('conversations', [MessageController::class, 'conversations']);
        Route::post('conversations', [MessageController::class, 'createConversation'])
            ->middleware('throttle:actions');
        Route::get('conversations/{conversation}', [MessageController::class, 'conversationInfo']);
        Route::post('conversations/{conversation}/read', [MessageController::class, 'markRead']);
        Route::post('conversations/{conversation}/block', [MessageController::class, 'blockConversation'])
            ->middleware('throttle:actions');
        Route::get('conversations/{conversation}/messages', [MessageController::class, 'messages']);
        Route::post('conversations/{conversation}/messages', [MessageController::class, 'sendMessage'])
            ->middleware('throttle:actions');
        Route::post('messages/{message}/react', [MessageController::class, 'react'])
            ->middleware('throttle:actions');
        Route::post('messages/{message}/report', [MessageController::class, 'reportMessage'])
            ->middleware('throttle:actions');
    });
});