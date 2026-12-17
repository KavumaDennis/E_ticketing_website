<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Notifications\ResetPasswordCodeNotification;
use App\Services\SocialTokenVerifier;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class AuthController extends ApiController
{
    /**
     * POST /api/v1/auth/register
     */
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => 'required|string|min:2|max:255',
            'last_name' => 'required|string|min:2|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
            'device_name' => 'nullable|string|max:255',
        ]);

        $baseUsername = \Illuminate\Support\Str::slug($validated['first_name'].'-'.$validated['last_name'], '_') ?: 'user';
        $username = $baseUsername;
        $suffix = 1;
        while (User::where('username', $username)->exists()) {
            $username = $baseUsername.'_'.($suffix++);
        }

        $user = User::create([
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $validated['email'],
            'username' => $username,
            'password' => Hash::make($validated['password']),
        ]);

        event(new Registered($user));

        // A fresh token is issued immediately. The mobile client can verify the
        // email later; the sign-in flow is intentionally not blocked.
        return response()->json([
            'success' => true,
            'message' => 'Registration successful. Please verify your email to unlock all features.',
            'data' => [
                'token' => $user->createToken($validated['device_name'] ?? 'mobile', ['*'])->plainTextToken,
                'user' => UserResource::one($user, includeEmail: true),
                'email_verified' => false,
            ],
        ], 201);
    }

    /**
     * POST /api/v1/auth/login
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'device_name' => 'nullable|string|max:255',
        ]);

        $user = User::where('email', $validated['email'])->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => 'Sorry, incorrect email or password.',
            ]);
        }

        if ($user->status === 'suspended') {
            return response()->json([
                'success' => false,
                'message' => 'This account has been suspended.',
                'errors' => [],
            ], 403);
        }

        $token = $user->createToken($validated['device_name'] ?? 'mobile', ['*']);

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'data' => [
                'token' => $token->plainTextToken,
                'user' => UserResource::one($user, includeEmail: true),
                'email_verified' => (bool) $user->email_verified_at,
            ],
        ], 200);
    }

    /**
     * POST /api/v1/auth/logout
     */
    public function logout(Request $request)
    {
        if ($token = $this->user()->currentAccessToken()) {
            $token->delete();
        }

        return response()->noContent();
    }

    /**
     * GET /api/v1/auth/me
     */
    public function me(): JsonResponse
    {
        return $this->ok('Authenticated user provided.', [
            'user' => UserResource::one($this->user(), includeEmail: true),
        ], 200);
    }
/**
     * POST /api/v1/auth/email/verification-notification
     * Resend the email verification link to the authenticated user.
     */
    public function resendVerification(Request $request): JsonResponse
    {
        $user = $this->user();

        if ($user->hasVerifiedEmail()) {
            return $this->ok('Email already verified.', [
                'email_verified' => true,
            ], 200);
        }

        $user->sendEmailVerificationNotification();

        return $this->ok('Verification link sent.');
    }

    /**
     * GET /api/v1/auth/email/verify/{id}/{hash}
     */
    public function verifyEmail(Request $request, string $id, string $hash): JsonResponse
    {
        $authUser = $this->user();

        if (! $request->hasValidSignature()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired verification link.',
                'errors' => [],
            ], 403);
        }

        if ((int) $authUser->id !== (int) $id) {
            return response()->json([
                'success' => false,
                'message' => 'You may only verify your own email address.',
                'errors' => [],
            ], 403);
        }

        $user = User::find($id);

        if (! $user || ! hash_equals((string) hash('sha1', $user->email), (string) $hash)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid verification link.',
                'errors' => [],
            ], 400);
        }

        if ($user->hasVerifiedEmail()) {
            return $this->ok('Email already verified.', [
                'email_verified' => true,
            ], 200);
        }

        $user->markEmailAsVerified();

        return $this->ok('Email verified successfully.', [
            'email_verified' => true,
        ], 200);
    }

    /**
     * POST /api/v1/auth/social/{provider}
     * Verify a Google, Facebook, or Apple token obtained on the mobile device
     * and issue a Sanctum bearer token.
     */
    public function socialLogin(Request $request, string $provider, SocialTokenVerifier $verifier): JsonResponse
    {
        $validated = $request->validate([
            'token' => 'required|string',
            'token_type' => 'nullable|string|in:id_token,access_token',
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'device_name' => 'nullable|string|max:255',
        ]);

        try {
            $claims = $verifier->verify($provider, $validated['token'], $validated['token_type'] ?? null);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => [],
            ], 422);
        }

        // Apple only sends the user's name on the very first sign-in from the mobile SDK.
        if (empty($claims['first_name']) && ! empty($validated['first_name'])) {
            $claims['first_name'] = trim($validated['first_name']);
        }
        if (empty($claims['last_name']) && ! empty($validated['last_name'])) {
            $claims['last_name'] = trim($validated['last_name']);
        }

        $user = $this->findOrCreateSocialUser($provider, $claims);

        if ($user->status === 'suspended') {
            return response()->json([
                'success' => false,
                'message' => 'This account has been suspended.',
                'errors' => [],
            ], 403);
        }

        $token = $user->createToken($validated['device_name'] ?? 'mobile', ['*']);

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'data' => [
                'token' => $token->plainTextToken,
                'user' => UserResource::one($user, includeEmail: true),
                'email_verified' => (bool) $user->email_verified_at,
            ],
        ], 200);
    }

    /**
     * GET /api/v1/auth/social/{provider}/redirect
     * Browser-based OAuth fallback for mobile devices when native SDK / client IDs
     * are delegated to the Laravel backend.
     */
    public function socialRedirect(Request $request, string $provider): RedirectResponse|JsonResponse
    {
        $mobileRedirect = trim((string) $request->query('redirect_uri', 'akavaako://auth/callback'));
        if (! $this->isAllowedMobileRedirect($mobileRedirect)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid mobile redirect URI.',
                'errors' => [],
            ], 422);
        }

        $clientId = trim((string) config("services.{$provider}.client_id", ''));
        if ($clientId === '') {
            $label = ucfirst($provider);

            return redirect()->away($this->appendQuery($mobileRedirect, [
                'error' => "{$label} sign-in is not configured on the server yet.",
            ]));
        }

        $state = Str::random(40);
        Cache::put("social_oauth_state:{$state}", [
            'provider' => $provider,
            'redirect_uri' => $mobileRedirect,
        ], now()->addMinutes(10));

        $callbackUrl = route('api.v1.auth.social.callback', ['provider' => $provider]);

        $authorizeUrl = match ($provider) {
            'google' => 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
                'client_id' => $clientId,
                'redirect_uri' => $callbackUrl,
                'response_type' => 'code',
                'scope' => 'openid email profile',
                'state' => $state,
                'prompt' => 'select_account',
            ]),
            'facebook' => 'https://www.facebook.com/v19.0/dialog/oauth?'.http_build_query([
                'client_id' => $clientId,
                'redirect_uri' => $callbackUrl,
                'response_type' => 'code',
                'scope' => 'email,public_profile',
                'state' => $state,
            ]),
            'apple' => 'https://appleid.apple.com/auth/authorize?'.http_build_query([
                'client_id' => $clientId,
                'redirect_uri' => $callbackUrl,
                'response_type' => 'code id_token',
                'response_mode' => 'form_post',
                'scope' => 'name email',
                'state' => $state,
                'nonce' => Str::random(24),
            ]),
            default => '',
        };

        return redirect()->away($authorizeUrl);
    }

    /**
     * GET|POST /api/v1/auth/social/{provider}/callback
     * Completes server-mediated mobile OAuth and redirects back to the app with
     * a short-lived one-time code (never placing a Sanctum token in the URL).
     */
    public function socialCallback(Request $request, string $provider, SocialTokenVerifier $verifier): RedirectResponse|JsonResponse
    {
        $state = (string) $request->input('state', '');
        $pending = $state !== '' ? Cache::pull("social_oauth_state:{$state}") : null;
        $mobileRedirect = is_array($pending) && ! empty($pending['redirect_uri'])
            ? (string) $pending['redirect_uri']
            : 'akavaako://auth/callback';

        if (! is_array($pending) || ($pending['provider'] ?? '') !== $provider) {
            return redirect()->away($this->appendQuery($mobileRedirect, [
                'error' => 'Sign-in session expired or invalid. Please try again.',
            ]));
        }

        if ($request->filled('error')) {
            $desc = (string) $request->input('error_description', $request->input('error'));

            return redirect()->away($this->appendQuery($mobileRedirect, [
                'error' => $desc ?: 'Sign-in was cancelled.',
            ]));
        }

        $callbackUrl = route('api.v1.auth.social.callback', ['provider' => $provider]);

        try {
            $tokenToVerify = '';
            $tokenType = null;
            $firstName = null;
            $lastName = null;

            if ($provider === 'google') {
                $code = (string) $request->input('code', '');
                $tokenResp = Http::timeout(10)->asForm()->post('https://oauth2.googleapis.com/token', [
                    'code' => $code,
                    'client_id' => (string) config('services.google.client_id'),
                    'client_secret' => (string) config('services.google.client_secret'),
                    'redirect_uri' => $callbackUrl,
                    'grant_type' => 'authorization_code',
                ]);
                if (! $tokenResp->successful()) {
                    throw new InvalidArgumentException('Could not complete Google sign-in.');
                }
                $tokenToVerify = (string) ($tokenResp->json('id_token') ?: $tokenResp->json('access_token'));
                $tokenType = $tokenResp->json('id_token') ? 'id_token' : 'access_token';
            } elseif ($provider === 'facebook') {
                $code = (string) $request->input('code', '');
                $tokenResp = Http::timeout(10)->get('https://graph.facebook.com/v19.0/oauth/access_token', [
                    'client_id' => (string) config('services.facebook.client_id'),
                    'client_secret' => (string) config('services.facebook.client_secret'),
                    'redirect_uri' => $callbackUrl,
                    'code' => $code,
                ]);
                if (! $tokenResp->successful()) {
                    throw new InvalidArgumentException('Could not complete Facebook sign-in.');
                }
                $tokenToVerify = (string) $tokenResp->json('access_token');
                $tokenType = 'access_token';
            } elseif ($provider === 'apple') {
                $tokenToVerify = (string) $request->input('id_token', '');
                $tokenType = 'id_token';
                $rawUser = $request->input('user');
                if (is_string($rawUser)) {
                    $decodedUser = json_decode($rawUser, true);
                    if (is_array($decodedUser)) {
                        $firstName = data_get($decodedUser, 'name.firstName');
                        $lastName = data_get($decodedUser, 'name.lastName');
                    }
                }
            }

            $claims = $verifier->verify($provider, $tokenToVerify, $tokenType);
            if (empty($claims['first_name']) && is_string($firstName) && trim($firstName) !== '') {
                $claims['first_name'] = trim($firstName);
            }
            if (empty($claims['last_name']) && is_string($lastName) && trim($lastName) !== '') {
                $claims['last_name'] = trim($lastName);
            }

            $user = $this->findOrCreateSocialUser($provider, $claims);

            if ($user->status === 'suspended') {
                return redirect()->away($this->appendQuery($mobileRedirect, [
                    'error' => 'This account has been suspended.',
                ]));
            }

            $exchangeCode = Str::random(48);
            Cache::put("social_exchange:{$exchangeCode}", [
                'user_id' => $user->id,
            ], now()->addSeconds(90));

            return redirect()->away($this->appendQuery($mobileRedirect, [
                'code' => $exchangeCode,
                'provider' => $provider,
            ]));
        } catch (InvalidArgumentException $e) {
            return redirect()->away($this->appendQuery($mobileRedirect, [
                'error' => $e->getMessage(),
            ]));
        } catch (\Throwable $e) {
            Log::warning('Mobile social OAuth callback failed', [
                'provider' => $provider,
                'error' => $e->getMessage(),
            ]);

            return redirect()->away($this->appendQuery($mobileRedirect, [
                'error' => 'Unable to complete sign-in right now. Please try again.',
            ]));
        }
    }

    /**
     * POST /api/v1/auth/social/exchange
     * Exchanges a short-lived one-time code from the OAuth redirect callback for a Sanctum session.
     */
    public function socialExchange(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => 'required|string',
            'device_name' => 'nullable|string|max:255',
        ]);

        $payload = Cache::pull('social_exchange:'.$validated['code']);
        if (! is_array($payload) || empty($payload['user_id'])) {
            return response()->json([
                'success' => false,
                'message' => 'Sign-in code is invalid or expired. Please try again.',
                'errors' => [],
            ], 422);
        }

        $user = User::find($payload['user_id']);
        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Account not found.',
                'errors' => [],
            ], 404);
        }

        if ($user->status === 'suspended') {
            return response()->json([
                'success' => false,
                'message' => 'This account has been suspended.',
                'errors' => [],
            ], 403);
        }

        $token = $user->createToken($validated['device_name'] ?? 'mobile', ['*']);

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'data' => [
                'token' => $token->plainTextToken,
                'user' => UserResource::one($user, includeEmail: true),
                'email_verified' => (bool) $user->email_verified_at,
            ],
        ], 200);
    }

    /**
     * @param  array{
     *   provider_id: string,
     *   email: ?string,
     *   email_verified: bool,
     *   first_name: ?string,
     *   last_name: ?string,
     *   avatar: ?string
     * }  $claims
     */
    protected function findOrCreateSocialUser(string $provider, array $claims): User
    {
        $column = match ($provider) {
            'google' => 'google_id',
            'facebook' => 'facebook_id',
            'apple' => 'apple_id',
            default => throw new InvalidArgumentException('Unsupported provider.'),
        };

        $providerId = $claims['provider_id'];
        $email = $claims['email'];
        $emailVerified = (bool) $claims['email_verified'];

        $user = User::where($column, $providerId)->first();

        if (! $user && $email) {
            $user = User::where('email', $email)->first();
        }

        if ($user) {
            $updates = [];
            if (empty($user->{$column})) {
                $updates[$column] = $providerId;
            }
            if (! empty($claims['avatar']) && empty($user->avatar) && empty($user->profile_pic)) {
                $updates['avatar'] = $claims['avatar'];
            }
            if ($updates !== []) {
                $user->fill($updates);
            }
            if ($emailVerified && ! $user->email_verified_at) {
                $user->email_verified_at = now();
            }
            if ($user->isDirty()) {
                $user->save();
            }

            return $user;
        }

        $fallbackFirst = match ($provider) {
            'google' => 'Google',
            'facebook' => 'Facebook',
            'apple' => 'Apple',
            default => 'Akavaako',
        };

        $firstName = $claims['first_name'] ?: $fallbackFirst;
        $lastName = $claims['last_name'] ?: 'User';
        $resolvedEmail = $email ?: sprintf('%s_%s@users.akavaako.com', $provider, substr(hash('sha256', $providerId), 0, 16));

        $baseUsername = Str::slug($firstName.'-'.$lastName, '_') ?: 'user';
        $username = $baseUsername;
        $suffix = 1;
        while (User::where('username', $username)->exists()) {
            $username = $baseUsername.'_'.($suffix++);
        }

        $user = User::create([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $resolvedEmail,
            'username' => $username,
            $column => $providerId,
            'avatar' => $claims['avatar'],
            'password' => Hash::make(Str::random(32)),
        ]);

        if ($emailVerified) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return $user;
    }

    protected function isAllowedMobileRedirect(string $uri): bool
    {
        return str_starts_with($uri, 'akavaako://')
            || str_starts_with($uri, 'exp+akavaako://')
            || str_starts_with($uri, 'exp://')
            || str_starts_with($uri, 'http://localhost')
            || str_starts_with($uri, 'https://localhost');
    }

    /**
     * @param  array<string, string>  $params
     */
    protected function appendQuery(string $url, array $params): string
    {
        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.http_build_query($params);
    }

    /**
     * POST /api/v1/auth/password/email
     */
    public function sendPasswordResetLink(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        $email = strtolower(trim($validated['email']));
        $user = User::where('email', $email)->first();

        // Avoid disclosing whether an email address is registered.
        if ($user) {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $expireMinutes = (int) config('auth.passwords.users.expire', 60);

            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $user->email],
                [
                    'token' => Hash::make($code),
                    'created_at' => now(),
                ]
            );

            try {
                $user->notify(new ResetPasswordCodeNotification($code, $expireMinutes));
            } catch (\Throwable $e) {
                Log::error('Failed to send password reset notification', [
                    'email' => $user->email,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $this->ok('If an account exists for that email, we have sent a 6-digit password reset code and link.');
    }

    /**
     * POST /api/v1/auth/password/reset
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'token' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $email = strtolower(trim($validated['email']));
        $rawToken = trim($validated['token']);

        $reset = DB::table('password_reset_tokens')
            ->where('email', $email)
            ->first();

        $expireMinutes = (int) config('auth.passwords.users.expire', 60);
        $isExpired = ! $reset
            || ! $reset->created_at
            || \Illuminate\Support\Carbon::parse($reset->created_at)->addMinutes($expireMinutes)->isPast();

        if (! $reset || $isExpired || ! Hash::check($rawToken, $reset->token)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired reset code.',
                'errors' => [],
            ], 422);
        }

        $user = User::where('email', $email)->first();
        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired reset code.',
                'errors' => [],
            ], 422);
        }

        $user->forceFill(['password' => Hash::make($validated['password'])])->save();
        // Revoke all existing API tokens after password change.
        $user->tokens()->delete();

        DB::table('password_reset_tokens')->where('email', $email)->delete();

        return $this->ok('Your password has been changed. You can now sign in.');
    }
}