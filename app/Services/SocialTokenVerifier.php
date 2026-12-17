<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Verifies OAuth / OIDC tokens from Google, Facebook, and Apple for mobile sign-in.
 */
class SocialTokenVerifier
{
    /**
     * Verify a provider token and return normalized profile claims.
     *
     * @return array{
     *   provider_id: string,
     *   email: ?string,
     *   email_verified: bool,
     *   first_name: ?string,
     *   last_name: ?string,
     *   avatar: ?string
     * }
     */
    public function verify(string $provider, string $token, ?string $tokenType = null): array
    {
        $token = trim($token);
        if ($token === '') {
            throw new InvalidArgumentException('Authentication token is required.');
        }

        return match ($provider) {
            'google' => $this->verifyGoogle($token, $tokenType),
            'facebook' => $this->verifyFacebook($token),
            'apple' => $this->verifyApple($token),
            default => throw new InvalidArgumentException('Unsupported social authentication provider.'),
        };
    }

    protected function verifyGoogle(string $token, ?string $tokenType): array
    {
        $looksLikeJwt = substr_count($token, '.') === 2;
        $useIdToken = $tokenType === 'id_token' || ($tokenType === null && $looksLikeJwt);

        if ($useIdToken) {
            $response = Http::timeout(10)->get('https://oauth2.googleapis.com/tokeninfo', [
                'id_token' => $token,
            ]);

            if (! $response->successful()) {
                throw new InvalidArgumentException('Google sign-in could not be verified. Please try again.');
            }

            $payload = $response->json();
            if (! is_array($payload) || empty($payload['sub'])) {
                throw new InvalidArgumentException('Invalid Google identity token.');
            }

            $allowedAudiences = $this->googleClientIds();
            if ($allowedAudiences !== [] && ! in_array((string) ($payload['aud'] ?? ''), $allowedAudiences, true)) {
                throw new InvalidArgumentException('Google token audience does not match this application.');
            }

            if (isset($payload['exp']) && (int) $payload['exp'] < time()) {
                throw new InvalidArgumentException('Google sign-in session expired. Please try again.');
            }

            $emailVerified = filter_var($payload['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
            [$firstName, $lastName] = $this->splitName(
                $payload['given_name'] ?? null,
                $payload['family_name'] ?? null,
                $payload['name'] ?? null
            );

            return [
                'provider_id' => (string) $payload['sub'],
                'email' => isset($payload['email']) ? strtolower(trim((string) $payload['email'])) : null,
                'email_verified' => $emailVerified,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'avatar' => isset($payload['picture']) ? (string) $payload['picture'] : null,
            ];
        }

        // Google OAuth access_token flow
        $response = Http::timeout(10)
            ->withToken($token)
            ->get('https://www.googleapis.com/oauth2/v3/userinfo');

        if (! $response->successful()) {
            throw new InvalidArgumentException('Google access token is invalid or expired.');
        }

        $payload = $response->json();
        if (! is_array($payload) || empty($payload['sub'])) {
            throw new InvalidArgumentException('Unable to read your Google profile.');
        }

        $emailVerified = filter_var($payload['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        [$firstName, $lastName] = $this->splitName(
            $payload['given_name'] ?? null,
            $payload['family_name'] ?? null,
            $payload['name'] ?? null
        );

        return [
            'provider_id' => (string) $payload['sub'],
            'email' => isset($payload['email']) ? strtolower(trim((string) $payload['email'])) : null,
            'email_verified' => $emailVerified,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'avatar' => isset($payload['picture']) ? (string) $payload['picture'] : null,
        ];
    }

    protected function verifyFacebook(string $token): array
    {
        $appId = trim((string) config('services.facebook.client_id', ''));
        $appSecret = trim((string) config('services.facebook.client_secret', ''));

        if ($appId !== '' && $appSecret !== '') {
            $debugResponse = Http::timeout(10)->get('https://graph.facebook.com/debug_token', [
                'input_token' => $token,
                'access_token' => $appId.'|'.$appSecret,
            ]);

            if (! $debugResponse->successful()) {
                throw new InvalidArgumentException('Facebook sign-in could not be verified. Please try again.');
            }

            $debugData = $debugResponse->json('data');
            if (
                ! is_array($debugData)
                || empty($debugData['is_valid'])
                || (string) ($debugData['app_id'] ?? '') !== $appId
            ) {
                throw new InvalidArgumentException('Invalid or expired Facebook token.');
            }
        }

        $response = Http::timeout(10)->get('https://graph.facebook.com/me', [
            'fields' => 'id,name,first_name,last_name,email,picture.type(large)',
            'access_token' => $token,
        ]);

        if (! $response->successful()) {
            throw new InvalidArgumentException('Facebook access token is invalid or expired.');
        }

        $payload = $response->json();
        if (! is_array($payload) || empty($payload['id'])) {
            throw new InvalidArgumentException('Unable to read your Facebook profile.');
        }

        [$firstName, $lastName] = $this->splitName(
            $payload['first_name'] ?? null,
            $payload['last_name'] ?? null,
            $payload['name'] ?? null
        );

        $email = isset($payload['email']) && trim((string) $payload['email']) !== ''
            ? strtolower(trim((string) $payload['email']))
            : null;

        $avatar = data_get($payload, 'picture.data.url');

        return [
            'provider_id' => (string) $payload['id'],
            'email' => $email,
            'email_verified' => $email !== null,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'avatar' => is_string($avatar) ? $avatar : null,
        ];
    }

    protected function verifyApple(string $identityToken): array
    {
        $parts = explode('.', $identityToken);
        if (count($parts) !== 3) {
            throw new InvalidArgumentException('Invalid Apple identity token format.');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
        $header = json_decode($this->base64UrlDecode($encodedHeader), true);
        $payload = json_decode($this->base64UrlDecode($encodedPayload), true);
        $signature = $this->base64UrlDecode($encodedSignature);

        if (! is_array($header) || ! is_array($payload) || $signature === '') {
            throw new InvalidArgumentException('Malformed Apple identity token.');
        }

        if (($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) {
            throw new InvalidArgumentException('Unsupported Apple token signature algorithm.');
        }

        if (($payload['iss'] ?? '') !== 'https://appleid.apple.com') {
            throw new InvalidArgumentException('Invalid Apple token issuer.');
        }

        if (empty($payload['sub'])) {
            throw new InvalidArgumentException('Apple identity token is missing subject.');
        }

        if (! isset($payload['exp']) || (int) $payload['exp'] < time()) {
            throw new InvalidArgumentException('Apple sign-in session expired. Please try again.');
        }

        $allowedAudiences = $this->appleAudiences();
        if ($allowedAudiences !== [] && ! in_array((string) ($payload['aud'] ?? ''), $allowedAudiences, true)) {
            throw new InvalidArgumentException('Apple token audience does not match this application.');
        }

        $jwk = $this->findAppleJwk((string) $header['kid']);
        if (! $jwk) {
            throw new InvalidArgumentException('Unable to match Apple signing key.');
        }

        $pem = $this->jwkToPem($jwk);
        $verified = openssl_verify($encodedHeader.'.'.$encodedPayload, $signature, $pem, OPENSSL_ALGO_SHA256);
        if ($verified !== 1) {
            throw new InvalidArgumentException('Apple identity token signature verification failed.');
        }

        $email = isset($payload['email']) && trim((string) $payload['email']) !== ''
            ? strtolower(trim((string) $payload['email']))
            : null;
        $emailVerified = filter_var($payload['email_verified'] ?? ($email !== null), FILTER_VALIDATE_BOOLEAN);

        return [
            'provider_id' => (string) $payload['sub'],
            'email' => $email,
            'email_verified' => $emailVerified,
            'first_name' => null,
            'last_name' => null,
            'avatar' => null,
        ];
    }

    /**
     * @return list<string>
     */
    protected function googleClientIds(): array
    {
        $configured = config('services.google.client_ids', []);
        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }

        $ids = array_filter(array_map('trim', array_merge(
            [(string) config('services.google.client_id', '')],
            is_array($configured) ? $configured : []
        )));

        return array_values(array_unique($ids));
    }

    /**
     * @return list<string>
     */
    protected function appleAudiences(): array
    {
        $configured = [
            (string) config('services.apple.client_id', ''),
            (string) config('services.apple.bundle_id', ''),
        ];

        return array_values(array_unique(array_filter(array_map('trim', $configured))));
    }

    /**
     * @return ?array<string, mixed>
     */
    protected function findAppleJwk(string $kid): ?array
    {
        $keys = Cache::remember('apple_auth_jwks', now()->addHours(6), function () {
            $response = Http::timeout(10)->get('https://appleid.apple.com/auth/keys');
            if (! $response->successful()) {
                return null;
            }

            $data = $response->json('keys');

            return is_array($data) ? $data : null;
        });

        if (! is_array($keys)) {
            Cache::forget('apple_auth_jwks');

            return null;
        }

        foreach ($keys as $key) {
            if (is_array($key) && ($key['kid'] ?? null) === $kid) {
                return $key;
            }
        }

        // Apple occasionally rotates keys — refresh cache once if kid wasn't found.
        Cache::forget('apple_auth_jwks');
        $response = Http::timeout(10)->get('https://appleid.apple.com/auth/keys');
        if (! $response->successful()) {
            return null;
        }

        $freshKeys = $response->json('keys');
        if (! is_array($freshKeys)) {
            return null;
        }
        Cache::put('apple_auth_jwks', $freshKeys, now()->addHours(6));

        foreach ($freshKeys as $key) {
            if (is_array($key) && ($key['kid'] ?? null) === $kid) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Convert an RSA JWK (n, e) to a PEM-encoded X.509 SubjectPublicKeyInfo key.
     *
     * @param  array<string, mixed>  $jwk
     */
    protected function jwkToPem(array $jwk): string
    {
        if (empty($jwk['n']) || empty($jwk['e'])) {
            throw new InvalidArgumentException('Invalid Apple RSA public key.');
        }

        $modulus = $this->base64UrlDecode((string) $jwk['n']);
        $exponent = $this->base64UrlDecode((string) $jwk['e']);

        $modulusEncoded = $this->derInteger($modulus);
        $exponentEncoded = $this->derInteger($exponent);
        $rsaPublicKey = $this->derSequence($modulusEncoded.$exponentEncoded);

        // rsaEncryption OID: 1.2.840.113549.1.1.1 + NULL params
        $algorithmIdentifier = $this->derSequence(
            "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00"
        );
        $bitString = "\x03".$this->derLength(strlen($rsaPublicKey) + 1)."\x00".$rsaPublicKey;
        $subjectPublicKeyInfo = $this->derSequence($algorithmIdentifier.$bitString);

        return "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode($subjectPublicKeyInfo), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
    }

    protected function derInteger(string $value): string
    {
        $value = ltrim($value, "\x00");
        if ($value === '') {
            $value = "\x00";
        }
        if ((ord($value[0]) & 0x80) !== 0) {
            $value = "\x00".$value;
        }

        return "\x02".$this->derLength(strlen($value)).$value;
    }

    protected function derSequence(string $value): string
    {
        return "\x30".$this->derLength(strlen($value)).$value;
    }

    protected function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }

        $packed = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($packed)).$packed;
    }

    protected function base64UrlDecode(string $input): string
    {
        $remainder = strlen($input) % 4;
        if ($remainder !== 0) {
            $input .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($input, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    protected function splitName(?string $first, ?string $last, ?string $full): array
    {
        $first = $first !== null ? trim($first) : '';
        $last = $last !== null ? trim($last) : '';

        if ($first !== '' || $last !== '') {
            return [$first !== '' ? $first : null, $last !== '' ? $last : null];
        }

        $full = $full !== null ? trim($full) : '';
        if ($full === '') {
            return [null, null];
        }

        $parts = preg_split('/\s+/', $full, 2) ?: [];

        return [
            isset($parts[0]) && $parts[0] !== '' ? $parts[0] : null,
            isset($parts[1]) && $parts[1] !== '' ? $parts[1] : null,
        ];
    }
}
