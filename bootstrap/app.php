<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->validateCsrfTokens(except: [
            '/momo/callback',
            '/airtel-money/callback',
            '/api/*',
        ]);

        $middleware->alias([
            'admin' => \App\Http\Middleware\AdminMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Consistent JSON error responses for the mobile API (/api/*).
        // Requests to web routes fall through to the default framework response.
        $apiError = fn ($request, string $message, int $status, array $errors = []) => $request->is('api/*')
            ? response()->json([
                'success' => false,
                'message' => $message,
                'errors' => $errors,
            ], $status)
            : null;

        $exceptions->render(function (ValidationException $e, Request $request) use ($apiError): mixed {
            return $apiError($request, 'Validation failed.', $e->status, $e->errors());
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($apiError): mixed {
            return $apiError($request, $e->getMessage(), 401);
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($apiError): mixed {
            return $apiError($request, $e->getMessage(), $e->getStatusCode());
        });
    })->create();