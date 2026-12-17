<?php

namespace App\Services\Pulse;

use App\Events\Pulse\PulseStreamCommentPosted;
use App\Events\Pulse\PulseStreamEnded;
use App\Events\Pulse\PulseStreamReactionSent;
use App\Events\Pulse\PulseStreamStarted;
use App\Events\Pulse\PulseStreamUpdated;
use App\Http\Resources\PulseStreamResource;
use App\Models\Event;
use App\Models\EventPulseSetting;
use App\Models\Notification;
use App\Models\PulseStream;
use App\Models\PulseStreamComment;
use App\Models\PulseStreamReaction;
use App\Models\PulseStreamViewer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Manages the full lifecycle of multi-user PULSE livestreams:
 *   scheduled -> active -> ended | failed
 *
 * Ensures accurate real-time viewer counts, stale stream cleanup when an event ends
 * or a broadcaster drops offline, replay consent enforcement, and Reverb notifications.
 */
class PulseStreamService
{
    public function __construct(
        private readonly StreamingProviderManager $providers,
        private readonly PulsePolicyService $policy,
    ) {
    }

    /**
     * Reconcile stale streams for an event:
     *  - If the event has ended/archived, close every still-open broadcast cleanly.
     *  - If a broadcaster's heartbeat timed out, mark the stream failed so dead tiles vanish.
     *  - Expire stale viewer sessions so viewer counts remain truthful.
     */
    public function reconcileEventStreams(Event $event, ?EventPulseSetting $settings = null): void
    {
        $settings ??= $this->policy->settingsFor($event);
        $status = $this->policy->statusFor($event, $settings);

        if (in_array($status, [EventPulseSetting::STATUS_ENDED, EventPulseSetting::STATUS_ARCHIVED], true)) {
            $open = PulseStream::where('event_id', $event->id)
                ->whereIn('status', [PulseStream::STATUS_SCHEDULED, PulseStream::STATUS_ACTIVE])
                ->get();

            foreach ($open as $stream) {
                $this->endStream($stream, 'event_ended');
            }

            return;
        }

        $heartbeatCutoff = now()->subSeconds(max(30, (int) config('pulse.streams.heartbeat_timeout_seconds', 90)));

        $staleActive = PulseStream::where('event_id', $event->id)
            ->where('status', PulseStream::STATUS_ACTIVE)
            ->where(function ($q) use ($heartbeatCutoff) {
                $q->whereNotNull('last_heartbeat_at')->where('last_heartbeat_at', '<', $heartbeatCutoff)
                    ->orWhere(fn ($q2) => $q2->whereNull('last_heartbeat_at')->where('started_at', '<', $heartbeatCutoff));
            })
            ->get();

        foreach ($staleActive as $stream) {
            $this->failStream($stream, 'Broadcaster connection timed out.');
        }

        // Clean up abandoned scheduled streams older than 2 minutes.
        PulseStream::where('event_id', $event->id)
            ->where('status', PulseStream::STATUS_SCHEDULED)
            ->where('created_at', '<', now()->subMinutes(2))
            ->update([
                'status' => PulseStream::STATUS_FAILED,
                'ended_at' => now(),
                'failure_reason' => 'Broadcast never connected.',
            ]);
    }

    /**
     * Create a scheduled broadcast record and provision provider credentials.
     *
     * @return array{stream: PulseStream, ingest: array}
     */
    public function startBroadcast(Event $event, User $broadcaster, array $data): array
    {
        $settings = $this->policy->settingsFor($event);
        $this->reconcileEventStreams($event, $settings);

        $provider = $this->providers->provider();

        $stream = PulseStream::create([
            'event_id' => $event->id,
            'user_id' => $broadcaster->id,
            'title' => isset($data['title']) ? trim((string) $data['title']) ?: null : null,
            'description' => isset($data['description']) ? trim((string) $data['description']) ?: null : null,
            'status' => PulseStream::STATUS_SCHEDULED,
            'provider' => $provider->driver(),
            'allow_replay' => $settings->allow_replays && (bool) ($data['allow_replay'] ?? false),
            'is_sensitive' => (bool) ($data['is_sensitive'] ?? false),
            'moderation_status' => PulseStream::MODERATION_APPROVED,
            'metadata' => [
                'orientation' => 'portrait',
                'event_name' => $event->event_name,
            ],
        ]);

        $ingest = $provider->provisionStream($stream, $broadcaster);

        $stream->load('user');

        return [
            'stream' => $stream,
            'ingest' => $ingest,
        ];
    }

    /**
     * Transition a scheduled broadcast to active once media publishing has begun.
     */
    public function markActive(PulseStream $stream): PulseStream
    {
        if ($stream->status === PulseStream::STATUS_ACTIVE) {
            $stream->last_heartbeat_at = now();
            $stream->save();

            return $stream->fresh(['user']);
        }

        if ($stream->status !== PulseStream::STATUS_SCHEDULED) {
            return $stream->fresh(['user']);
        }

        $stream->status = PulseStream::STATUS_ACTIVE;
        $stream->started_at = $stream->started_at ?? now();
        $stream->last_heartbeat_at = now();
        $stream->save();

        // Start optional server-side recording ONLY when the broadcaster explicitly consented.
        if ($stream->allow_replay && ! $stream->provider_egress_id) {
            $egressId = $this->providers->provider($stream->provider)->startRecording($stream);
            if ($egressId) {
                $stream->provider_egress_id = $egressId;
                $stream->save();
            }
        }

        $stream->load('user');
        $activeCount = PulseStream::where('event_id', $stream->event_id)->active()->count();

        $this->safeBroadcast(new PulseStreamStarted(
            $stream->event_id,
            PulseStreamResource::one($stream),
            $activeCount
        ));

        // Notify broadcaster's followers (capped to avoid large fanout stalls) that they went live.
        if ($stream->user) {
            $broadcaster = $stream->user;
            $eventName = $stream->event?->event_name ?: 'an event';
            $followerIds = $broadcaster->followers()->limit(50)->pluck('follower_id');
            if ($followerIds->isNotEmpty()) {
                $followers = User::whereIn('id', $followerIds)->get();
                $name = $broadcaster->full_name ?: ($broadcaster->username ?: 'Someone');
                foreach ($followers as $follower) {
                    if ((int) $follower->id === (int) $broadcaster->id) {
                        continue;
                    }
                    Notification::record(
                        'pulse_stream_live',
                        $follower,
                        'Live on PULSE',
                        $name.' went live from '.$eventName.'.',
                        $stream->event ?: $stream,
                        $broadcaster,
                        [
                            'event_id' => (int) $stream->event_id,
                            'stream_id' => (int) $stream->id,
                            'event_name' => $stream->event?->event_name,
                        ]
                    );
                }
            }
        }

        return $stream;
    }

    public function heartbeat(PulseStream $stream): PulseStream
    {
        if ($stream->status === PulseStream::STATUS_SCHEDULED) {
            return $this->markActive($stream);
        }

        if ($stream->status === PulseStream::STATUS_ACTIVE) {
            $stream->last_heartbeat_at = now();
            $stream->save();
            $this->recountViewers($stream);
        }

        return $stream->fresh(['user']);
    }

    public function endStream(PulseStream $stream, string $reason = 'broadcaster_ended', ?User $moderator = null): PulseStream
    {
        if (in_array($stream->status, [PulseStream::STATUS_ENDED, PulseStream::STATUS_FAILED], true)) {
            return $stream->fresh(['user']);
        }

        $stream->status = PulseStream::STATUS_ENDED;
        $stream->ended_at = now();
        $stream->viewer_count = 0;

        if ($moderator) {
            $stream->moderation_status = PulseStream::MODERATION_TERMINATED;
            $stream->moderated_by = $moderator->id;
            $stream->moderation_reason = $reason;
            // Terminated broadcasts must never become public highlights or replays.
            $stream->allow_replay = false;
            $stream->replay_url = null;
        }

        $stream->save();

        PulseStreamViewer::where('stream_id', $stream->id)
            ->whereNull('left_at')
            ->update(['left_at' => now()]);

        $this->providers->provider($stream->provider)->terminateStream($stream);

        $activeCount = PulseStream::where('event_id', $stream->event_id)->active()->count();

        $this->safeBroadcast(new PulseStreamEnded(
            $stream->event_id,
            $stream->id,
            $stream->uuid,
            $reason,
            $activeCount
        ));

        return $stream->fresh(['user']);
    }

    public function failStream(PulseStream $stream, string $reason): PulseStream
    {
        if (in_array($stream->status, [PulseStream::STATUS_ENDED, PulseStream::STATUS_FAILED], true)) {
            return $stream->fresh(['user']);
        }

        $stream->status = PulseStream::STATUS_FAILED;
        $stream->ended_at = now();
        $stream->viewer_count = 0;
        $stream->failure_reason = mb_substr($reason, 0, 255);
        $stream->save();

        PulseStreamViewer::where('stream_id', $stream->id)
            ->whereNull('left_at')
            ->update(['left_at' => now()]);

        $this->providers->provider($stream->provider)->terminateStream($stream);

        $activeCount = PulseStream::where('event_id', $stream->event_id)->active()->count();

        $this->safeBroadcast(new PulseStreamEnded(
            $stream->event_id,
            $stream->id,
            $stream->uuid,
            'failed',
            $activeCount
        ));

        return $stream->fresh(['user']);
    }

    /**
     * Join a viewer to an active stream and issue a subscribe-only streaming grant.
     *
     * @return array{stream: PulseStream, session_key: string, playback: array}
     */
    public function joinAsViewer(PulseStream $stream, ?User $viewer, ?string $sessionKey = null): array
    {
        $sessionKey = $sessionKey ? substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $sessionKey) ?: '', 0, 64) : '';
        if ($sessionKey === '') {
            $sessionKey = Str::random(32);
        }

        if ($stream->isLive()) {
            PulseStreamViewer::updateOrCreate(
                ['stream_id' => $stream->id, 'session_key' => $sessionKey],
                [
                    'user_id' => $viewer?->id,
                    'joined_at' => now(),
                    'last_seen_at' => now(),
                    'left_at' => null,
                ]
            );
            $this->recountViewers($stream, broadcastUpdate: true);
        }

        $playback = $this->providers
            ->provider($stream->provider)
            ->issueViewerGrant($stream, $viewer, $sessionKey);

        return [
            'stream' => $stream->fresh(['user']),
            'session_key' => $sessionKey,
            'playback' => $playback,
        ];
    }

    public function viewerHeartbeat(PulseStream $stream, string $sessionKey): PulseStream
    {
        PulseStreamViewer::where('stream_id', $stream->id)
            ->where('session_key', $sessionKey)
            ->whereNull('left_at')
            ->update(['last_seen_at' => now()]);

        $this->recountViewers($stream);

        return $stream->fresh(['user']);
    }

    public function leaveAsViewer(PulseStream $stream, string $sessionKey): PulseStream
    {
        PulseStreamViewer::where('stream_id', $stream->id)
            ->where('session_key', $sessionKey)
            ->whereNull('left_at')
            ->update(['left_at' => now()]);

        $this->recountViewers($stream, broadcastUpdate: true);

        return $stream->fresh(['user']);
    }

    public function postComment(PulseStream $stream, User $user, string $body): PulseStreamComment
    {
        $comment = DB::transaction(function () use ($stream, $user, $body) {
            $row = PulseStreamComment::create([
                'stream_id' => $stream->id,
                'event_id' => $stream->event_id,
                'user_id' => $user->id,
                'body' => trim($body),
                'moderation_status' => 'approved',
            ]);

            $stream->increment('comments_count');

            return $row;
        });

        $comment->load('user');

        $this->safeBroadcast(new PulseStreamCommentPosted(
            $stream->id,
            $stream->event_id,
            PulseStreamResource::comment($comment)
        ));

        if ($stream->user && (int) $stream->user_id !== (int) $user->id) {
            $actorName = $user->full_name ?: ($user->username ?: 'Someone');
            Notification::record(
                'pulse_stream_comment',
                $stream->user,
                'Live stream comment',
                $actorName.' commented on your live stream: '.trim($body),
                $stream->event ?: $stream,
                $user,
                [
                    'event_id' => (int) $stream->event_id,
                    'stream_id' => (int) $stream->id,
                    'comment' => trim($body),
                ]
            );
        }

        return $comment;
    }

    public function sendReaction(PulseStream $stream, User $user, string $emoji): array
    {
        DB::transaction(function () use ($stream, $user, $emoji) {
            PulseStreamReaction::create([
                'stream_id' => $stream->id,
                'event_id' => $stream->event_id,
                'user_id' => $user->id,
                'emoji' => $emoji,
                'created_at' => now(),
            ]);

            $stream->increment('reactions_count');
        });

        $count = (int) $stream->fresh()->reactions_count;

        $this->safeBroadcast(new PulseStreamReactionSent(
            $stream->id,
            $stream->event_id,
            $emoji,
            $user->id,
            $user->username ?: $user->full_name,
            $count
        ));

        return [
            'emoji' => $emoji,
            'reactions_count' => $count,
        ];
    }

    /**
     * Handle LiveKit lifecycle webhooks (room_started, room_finished, participant_left, egress_ended).
     */
    public function handleLiveKitWebhook(array $payload): void
    {
        $eventName = (string) ($payload['event'] ?? '');
        $roomName = (string) ($payload['room']['name'] ?? $payload['egressInfo']['roomName'] ?? '');

        if ($roomName === '') {
            return;
        }

        $stream = PulseStream::where('provider_room_name', $roomName)->first();
        if (! $stream) {
            return;
        }

        if ($eventName === 'room_started' || $eventName === 'track_published') {
            if ($stream->status === PulseStream::STATUS_SCHEDULED) {
                $this->markActive($stream);
            }

            return;
        }

        if ($eventName === 'participant_left') {
            $identity = (string) ($payload['participant']['identity'] ?? '');
            if (str_starts_with($identity, 'broadcaster_')) {
                $this->endStream($stream, 'broadcaster_disconnected');
            }

            return;
        }

        if ($eventName === 'room_finished') {
            $this->endStream($stream, 'room_finished');

            return;
        }

        if ($eventName === 'egress_ended' && $stream->allow_replay) {
            $fileResults = $payload['egressInfo']['fileResults'] ?? [];
            $first = is_array($fileResults) ? ($fileResults[0] ?? null) : null;
            $location = is_array($first) ? ($first['location'] ?? $first['filename'] ?? null) : null;
            if (is_string($location) && $location !== '') {
                $base = rtrim((string) config('pulse.livekit.egress_public_base_url', ''), '/');
                $stream->replay_url = str_starts_with($location, 'http')
                    ? $location
                    : ($base !== '' ? "{$base}/".ltrim($location, '/') : $location);
                $stream->save();
            }
        }
    }

    private function recountViewers(PulseStream $stream, bool $broadcastUpdate = false): void
    {
        $cutoff = now()->subSeconds(max(20, (int) config('pulse.streams.viewer_timeout_seconds', 60)));

        PulseStreamViewer::where('stream_id', $stream->id)
            ->whereNull('left_at')
            ->where('last_seen_at', '<', $cutoff)
            ->update(['left_at' => now()]);

        $count = PulseStreamViewer::where('stream_id', $stream->id)
            ->whereNull('left_at')
            ->count();

        $changed = (int) $stream->viewer_count !== $count;

        $stream->viewer_count = $count;
        if ($count > (int) $stream->peak_viewer_count) {
            $stream->peak_viewer_count = $count;
        }
        $stream->save();

        if ($broadcastUpdate && $changed) {
            $this->safeBroadcast(new PulseStreamUpdated(
                $stream->event_id,
                $stream->id,
                $stream->uuid,
                $stream->status,
                $count
            ));
        }
    }

    private function safeBroadcast(object $event): void
    {
        try {
            broadcast($event);
        } catch (\Throwable $e) {
            Log::warning('Pulse realtime broadcast skipped because Reverb is unavailable.', [
                'event' => $event::class,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
