<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends ApiController
{
    /**
     * POST /api/v1/auth/register
     */
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => 'required|string|min:4|max:255',
            'last_name' => 'required|string|min:4|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $user = User::create([
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $validated['email'],
            'username' => strtolower($validated['email']),
            'password' => Hash::make($validated['password']),
        ]);

        event(new Registered($user));

        // A fresh token is issued immediately. The mobile client can verify the
        // email later; the sign-in flow is intentionally not blocked.
        return response()->json([
            'success' => true,
            'message' => 'Registration successful. Please verify your email to unlock all features.',
            'data' => [
                'token' => $user->createToken('mobile', ['*'])->plainTextToken,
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
    public function logout(Request $request): JsonResponse
    {
        if ($token = $this->user()->currentAccessToken()) {
            $token->delete();
        }

        return response()->json([
            'success' => true,
            'message' => 'Logged out.',
            'data' => [],
        ], 204);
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

        $user->update(['email_verified_at' => now()]);

        return $this->ok('Email verified successfully.', [
            'email_verified' => true,
        ], 200);
    }

    /**
     * POST /api/v1/auth/password/email
     */
    public function sendPasswordResetLink(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email|exists:users,email',
        ]);

        $status = Password::sendResetLink($request->only('email'));

        if ($status === Password::RESET_LINK_SENT) {
            return $this->ok('We have e-mailed your password reset link.');
        }

        return response()->json([
            'success' => false,
            'message' => 'Unable to send the password reset link.',
            'errors' => ['email' => [$status]],
        ], 422);
    }

    /**
     * POST /api/v1/auth/password/reset
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email|exists:users,email',
            'token' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $reset = DB::table('password_reset_tokens')
            ->where('email', $request->email)
            ->first();

        if (! $reset || ! Hash::check((string) $request->token, $reset->token)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired reset token.',
                'errors' => [],
            ], 422);
        }

        User::where('email', $request->email)->update([
            'password' => Hash::make($request->password),
        ]);

        DB::table('password_reset_tokens')->where('email', $request->email)->delete();

        return $this->ok('Your password has been changed. You can now sign in.');
    }
}