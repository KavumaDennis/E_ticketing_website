<?php

namespace App\Services\Pulse;

use App\Contracts\Pulse\StreamingProviderInterface;
use App\Models\PulseStream;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * LiveKit WebRTC SFU integration for Akavaako PULSE.
 *
 * Implements LiveKit's AccessToken (HS256 JWT), Twirp RoomService / Egress API,
 * and signed webhook verification using only standard PHP cryptography so no
 * extra native PHP extensions are required.
 */
class LiveKitStreamingProvider implements StreamingProviderInterface
{
    public function driver(): string
    {
        return 'livekit';
    }

    public function isConfigured(): bool
    {
        return $this->wsUrl() !== '' && $this->apiKey() !== '' && $this->apiSecret() !== '';
    }

    public function provisionStream(PulseStream $stream, User $broadcaster): array
    {
        $roomName = $stream->provider_room_name;

        // Best-effort room creation via LiveKit RoomService; LiveKit also auto-creates
        // rooms on join when roomCreate is granted on the broadcaster token.
        $this->callTwirp('livekit.RoomService/CreateRoom', [
            'name' => $roomName,
            'empty_timeout' => 120,
            'max_participants' => 500,
            'metadata' => json_encode([
                'event_id' => $stream->event_id,
                'stream_id' => $stream->id,
                'stream_uuid' => $stream->uuid,
                'broadcaster_id' => $broadcaster->id,
            ]),
        ], [
            'roomCreate' => true,
            'roomAdmin' => true,
            'room' => $roomName,
        ]);

        $ttl = $this->tokenTtl();
        $identity = sprintf('broadcaster_%d_%s', $broadcaster->id, substr(str_replace('-', '', $stream->uuid), 0, 8));

        $token = $this->signJwt([
            'iss' => $this->apiKey(),
            'sub' => $identity,
            'name' => $broadcaster->full_name ?: ($broadcaster->username ?: 'Broadcaster'),
            'nbf' => time() - 5,
            'exp' => time() + $ttl,
            'jti' => (string) Str::uuid(),
            'metadata' => json_encode([
                'role' => 'broadcaster',
                'user_id' => $broadcaster->id,
                'username' => $broadcaster->username,
            ]),
            'video' => [
                'roomJoin' => true,
                'roomCreate' => true,
                'room' => $roomName,
                'canPublish' => true,
                'canPublishSources' => ['camera', 'microphone'],
                'canSubscribe' => false,
                'canPublishData' => true,
            ],
        ]);

        return [
            'driver' => $this->driver(),
            'configured' => $this->isConfigured(),
            'ws_url' => $this->wsUrl(),
            'room_name' => $roomName,
            'identity' => $identity,
            'token' => $token,
            'expires_at' => now()->addSeconds($ttl)->toIso8601String(),
            'playback_url' => $stream->playback_url,
        ];
    }

    public function issueCallParticipantGrant(string $roomName, User $user, string $callType = 'voice'): array
    {
        $ttl = $this->tokenTtl();
        $identity = sprintf('call_%d_%s', $user->id, substr(Str::random(8), 0, 8));

        $token = $this->signJwt([
            'iss' => $this->apiKey(),
            'sub' => $identity,
            'name' => $user->full_name ?: ($user->username ?: 'Akavaako User'),
            'nbf' => time() - 5,
            'exp' => time() + $ttl,
            'jti' => (string) Str::uuid(),
            'metadata' => json_encode([
                'role' => 'call_participant',
                'call_type' => $callType,
                'user_id' => $user->id,
                'username' => $user->username,
            ]),
            'video' => [
                'roomJoin' => true,
                'roomCreate' => true,
                'room' => $roomName,
                'canPublish' => true,
                'canPublishSources' => ['camera', 'microphone'],
                'canSubscribe' => true,
                'canPublishData' => true,
            ],
        ]);

        return [
            'driver' => $this->driver(),
            'configured' => $this->isConfigured(),
            'ws_url' => $this->wsUrl(),
            'room_name' => $roomName,
            'identity' => $identity,
            'token' => $token,
            'expires_at' => now()->addSeconds($ttl)->toIso8601String(),
        ];
    }

    public function issueViewerGrant(PulseStream $stream, ?User $viewer, string $sessionKey): array
    {
        $roomName = $stream->provider_room_name;
        $ttl = $this->tokenTtl();
        $identity = $viewer
            ? sprintf('viewer_%d_%s', $viewer->id, substr($sessionKey, 0, 8))
            : sprintf('guest_%s', substr($sessionKey, 0, 12));

        $token = $this->signJwt([
            'iss' => $this->apiKey(),
            'sub' => $identity,
            'name' => $viewer ? ($viewer->full_name ?: $viewer->username ?: 'Viewer') : 'Guest',
            'nbf' => time() - 5,
            'exp' => time() + $ttl,
            'jti' => (string) Str::uuid(),
            'metadata' => json_encode([
                'role' => 'viewer',
                'user_id' => $viewer?->id,
            ]),
            'video' => [
                'roomJoin' => true,
                'room' => $roomName,
                'canPublish' => false,
                'canSubscribe' => true,
                'canPublishData' => false,
            ],
        ]);

        return [
            'driver' => $this->driver(),
            'configured' => $this->isConfigured(),
            'ws_url' => $this->wsUrl(),
            'room_name' => $roomName,
            'identity' => $identity,
            'token' => $token,
            'expires_at' => now()->addSeconds($ttl)->toIso8601String(),
            'playback_url' => $stream->playback_url,
            'replay_url' => $stream->allow_replay ? $stream->replay_url : null,
        ];
    }

    public function startRecording(PulseStream $stream): ?string
    {
        if (! $stream->allow_replay || ! config('pulse.livekit.egress_enabled')) {
            return null;
        }

        $bucket = (string) config('pulse.livekit.egress_s3_bucket');
        if ($bucket === '') {
            return null;
        }

        $filepath = sprintf('pulse/replays/event_%d/%s.mp4', $stream->event_id, $stream->uuid);

        $response = $this->callTwirp('livekit.Egress/StartRoomCompositeEgress', [
            'room_name' => $stream->provider_room_name,
            'layout' => 'single-speaker',
            'file_outputs' => [
                [
                    'file_type' => 'MP4',
                    'filepath' => $filepath,
                    's3' => [
                        'access_key' => (string) config('pulse.livekit.egress_s3_access_key'),
                        'secret' => (string) config('pulse.livekit.egress_s3_secret'),
                        'region' => (string) config('pulse.livekit.egress_s3_region', 'us-east-1'),
                        'bucket' => $bucket,
                    ],
                ],
            ],
        ], [
            'roomRecord' => true,
            'room' => $stream->provider_room_name,
        ]);

        return is_array($response) ? ($response['egress_id'] ?? null) : null;
    }

    public function terminateStream(PulseStream $stream): void
    {
        if (! $this->isConfigured()) {
            return;
        }

        $this->callTwirp('livekit.RoomService/DeleteRoom', [
            'room' => $stream->provider_room_name,
        ], [
            'roomCreate' => true,
            'roomAdmin' => true,
            'room' => $stream->provider_room_name,
        ]);
    }

    public function verifyWebhook(string $rawBody, ?string $authorizationHeader): ?array
    {
        if (! $authorizationHeader || $this->apiSecret() === '' || $this->apiKey() === '') {
            return null;
        }

        $jwt = trim(preg_replace('/^Bearer\s+/i', '', $authorizationHeader) ?? '');
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }

        [$encodedHeader, $encodedPayload, $encodedSig] = $parts;
        $header = json_decode($this->base64UrlDecode($encodedHeader), true);
        $claims = json_decode($this->base64UrlDecode($encodedPayload), true);

        if (! is_array($header) || ! is_array($claims) || ($header['alg'] ?? null) !== 'HS256') {
            return null;
        }

        $expectedSig = $this->base64UrlEncode(
            hash_hmac('sha256', "{$encodedHeader}.{$encodedPayload}", $this->apiSecret(), true)
        );

        if (! hash_equals($expectedSig, $encodedSig)) {
            return null;
        }

        if (($claims['iss'] ?? null) !== $this->apiKey()) {
            return null;
        }

        if (isset($claims['exp']) && (int) $claims['exp'] < time() - 30) {
            return null;
        }

        // LiveKit signs the SHA-256 hash of the raw HTTP body inside the JWT `sha256` claim.
        if (isset($claims['sha256'])) {
            $expectedHash = base64_encode(hash('sha256', $rawBody, true));
            if (! hash_equals($expectedHash, (string) $claims['sha256'])) {
                return null;
            }
        }

        $decoded = json_decode($rawBody, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function callTwirp(string $method, array $payload, array $videoGrants): ?array
    {
        $apiUrl = $this->apiUrl();
        if ($apiUrl === '' || ! $this->isConfigured()) {
            return null;
        }

        try {
            $adminToken = $this->signJwt([
                'iss' => $this->apiKey(),
                'sub' => 'akavaako-laravel',
                'nbf' => time() - 5,
                'exp' => time() + 60,
                'jti' => (string) Str::uuid(),
                'video' => $videoGrants,
            ]);

            $response = Http::timeout(5)
                ->withToken($adminToken)
                ->acceptJson()
                ->post(rtrim($apiUrl, '/').'/twirp/'.ltrim($method, '/'), $payload);

            if ($response->successful()) {
                return $response->json();
            }

            Log::warning('LiveKit Twirp call returned non-2xx', [
                'method' => $method,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 300),
            ]);
        } catch (\Throwable $e) {
            Log::warning('LiveKit Twirp call failed', [
                'method' => $method,
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    private function signJwt(array $claims): string
    {
        $header = ['alg' => 'HS256', 'typ' => 'JWT'];
        $segments = [
            $this->base64UrlEncode(json_encode($header, JSON_UNESCAPED_SLASHES)),
            $this->base64UrlEncode(json_encode($claims, JSON_UNESCAPED_SLASHES)),
        ];
        $signingInput = implode('.', $segments);
        $signature = hash_hmac('sha256', $signingInput, $this->apiSecret(), true);
        $segments[] = $this->base64UrlEncode($signature);

        return implode('.', $segments);
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }

        return base64_decode(strtr($data, '-_', '+/')) ?: '';
    }

    private function wsUrl(): string
    {
        return trim((string) config('pulse.livekit.ws_url', ''));
    }

    private function apiUrl(): string
    {
        $explicit = trim((string) config('pulse.livekit.api_url', ''));
        if ($explicit !== '') {
            return $explicit;
        }

        $ws = $this->wsUrl();
        if ($ws === '') {
            return '';
        }

        return preg_replace('/^ws(s?):\/\//i', 'http$1://', $ws) ?: '';
    }

    private function apiKey(): string
    {
        return trim((string) config('pulse.livekit.api_key', ''));
    }

    private function apiSecret(): string
    {
        return trim((string) config('pulse.livekit.api_secret', ''));
    }

    private function tokenTtl(): int
    {
        return max(300, (int) config('pulse.livekit.token_ttl_seconds', 3600));
    }
}
