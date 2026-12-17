<?php

namespace App\Contracts\Pulse;

use App\Models\PulseStream;
use App\Models\User;

interface StreamingProviderInterface
{
    public function driver(): string;

    /** Whether backend credentials and server URL are configured for live ingestion. */
    public function isConfigured(): bool;

    /**
     * Provision a broadcast room/channel and return short-lived publisher credentials.
     * Private API secrets must never be included in the returned payload.
     */
    public function provisionStream(PulseStream $stream, User $broadcaster): array;

    /**
     * Issue a signed, subscribe-only viewer access grant for an active stream.
     */
    public function issueViewerGrant(PulseStream $stream, ?User $viewer, string $sessionKey): array;

    /**
     * Start server-side recording (egress) when the broadcaster explicitly opted into replay.
     */
    public function startRecording(PulseStream $stream): ?string;

    /**
     * Tear down live ingestion/room resources when a broadcast ends or is moderated.
     */
    public function terminateStream(PulseStream $stream): void;

    /**
     * Verify and decode an incoming provider webhook request.
     * Returns null when the signature or payload digest is invalid.
     */
    public function verifyWebhook(string $rawBody, ?string $authorizationHeader): ?array;
}
