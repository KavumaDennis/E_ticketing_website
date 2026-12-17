<?php

namespace App\Services\Pulse;

use App\Events\Pulse\PulseMomentCreated;
use App\Events\Pulse\PulseMomentUpdated;
use App\Http\Resources\PulseMomentResource;
use App\Models\Event;
use App\Models\Notification;
use App\Models\PulseMoment;
use App\Models\PulseMomentComment;
use App\Models\PulseMomentReaction;
use App\Models\Trend;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PulseMomentService
{
    public const IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
        'image/heic',
        'image/heif',
    ];

    public const VIDEO_MIMES = [
        'video/mp4',
        'video/quicktime',
        'video/webm',
        'video/3gpp',
        'video/x-m4v',
    ];

    /**
     * Validate sniffed media bytes, persist to private storage (or public disk) and create moment.
     *
     * @throws \InvalidArgumentException
     */
    public function create(Event $event, User $user, UploadedFile $file, array $data): PulseMoment
    {
        $mime = strtolower((string) $file->getMimeType());
        $sizeBytes = (int) ($file->getSize() ?: 0);
        $sizeKb = (int) ceil($sizeBytes / 1024);

        $isImage = in_array($mime, self::IMAGE_MIMES, true);
        $isVideo = in_array($mime, self::VIDEO_MIMES, true);

        if (! $isImage && ! $isVideo) {
            throw new \InvalidArgumentException("Unsupported media format ({$mime}). Please upload a photo (JPG, PNG, WebP) or video (MP4, MOV, WebM).");
        }

        $maxKb = $isVideo
            ? (int) config('pulse.moments.max_video_kb', 61440)
            : (int) config('pulse.moments.max_image_kb', 15360);

        if ($sizeKb > $maxKb) {
            throw new \InvalidArgumentException(sprintf(
                '%s cannot exceed %d MB.',
                $isVideo ? 'Videos' : 'Photos',
                (int) round($maxKb / 1024)
            ));
        }

        $maxDuration = (int) config('pulse.moments.max_video_seconds', 90);
        $duration = isset($data['duration_seconds']) ? (int) $data['duration_seconds'] : null;
        if ($isVideo && $duration !== null && $duration > $maxDuration) {
            throw new \InvalidArgumentException("Event moment videos must be {$maxDuration} seconds or shorter.");
        }

        $mediaType = $isVideo ? PulseMoment::TYPE_VIDEO : PulseMoment::TYPE_IMAGE;
        $directory = sprintf('pulse/moments/%d', $event->id);
        $path = $file->store($directory, 'public');

        if (! $path) {
            throw new \RuntimeException('Failed to store event moment media.');
        }

        $thumbnailPath = null;
        if (! empty($data['thumbnail']) && $data['thumbnail'] instanceof UploadedFile) {
            $thumbMime = strtolower((string) $data['thumbnail']->getMimeType());
            if (in_array($thumbMime, self::IMAGE_MIMES, true)) {
                $thumbnailPath = $data['thumbnail']->store($directory.'/thumbs', 'public');
            }
        }

        try {
            $moment = DB::transaction(function () use ($event, $user, $mediaType, $path, $thumbnailPath, $mime, $sizeBytes, $duration, $data) {
                $moment = PulseMoment::create([
                    'event_id' => $event->id,
                    'user_id' => $user->id,
                    'media_type' => $mediaType,
                    'media_path' => $path,
                    'thumbnail_path' => $thumbnailPath,
                    'mime_type' => $mime,
                    'file_size' => $sizeBytes,
                    'width' => isset($data['width']) ? (int) $data['width'] : null,
                    'height' => isset($data['height']) ? (int) $data['height'] : null,
                    'duration_seconds' => $isVideo = $mediaType === PulseMoment::TYPE_VIDEO ? $duration : null,
                    'caption' => isset($data['caption']) ? trim((string) $data['caption']) ?: null : null,
                    'is_sensitive' => (bool) ($data['is_sensitive'] ?? false),
                    'moderation_status' => PulseMoment::MODERATION_APPROVED,
                ]);

                // Optional user-consented promotion to public Trends (never automatic).
                if (! empty($data['share_to_trends']) && ! $moment->is_sensitive) {
                    $this->promoteToTrendInternal($moment, $user);
                }

                return $moment;
            });
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($path);
            if ($thumbnailPath) {
                Storage::disk('public')->delete($thumbnailPath);
            }
            throw $e;
        }

        $moment->load(['user', 'reactions']);
        $totalMoments = PulseMoment::where('event_id', $event->id)->visible()->count();

        $this->safeBroadcast(new PulseMomentCreated(
            $event->id,
            PulseMomentResource::one($moment, $user),
            $totalMoments
        ));

        return $moment;
    }

    public function toggleReaction(PulseMoment $moment, User $user, string $reaction): array
    {
        $result = DB::transaction(function () use ($moment, $user, $reaction) {
            $existing = PulseMomentReaction::where('moment_id', $moment->id)
                ->where('user_id', $user->id)
                ->where('reaction', $reaction)
                ->first();

            if ($existing) {
                $existing->delete();
                $active = false;
            } else {
                PulseMomentReaction::create([
                    'moment_id' => $moment->id,
                    'user_id' => $user->id,
                    'reaction' => $reaction,
                ]);
                $active = true;
            }

            $likesCount = PulseMomentReaction::where('moment_id', $moment->id)
                ->where('reaction', 'heart')
                ->count();
            $reactionsCount = PulseMomentReaction::where('moment_id', $moment->id)->count();

            $moment->likes_count = $likesCount;
            $moment->reactions_count = $reactionsCount;
            $moment->save();

            return [
                'active' => $active,
                'reaction' => $reaction,
                'likes_count' => $likesCount,
                'reactions_count' => $reactionsCount,
            ];
        });

        $this->safeBroadcast(new PulseMomentUpdated(
            $moment->event_id,
            $moment->id,
            $result['likes_count'],
            $result['reactions_count'],
            (int) $moment->comments_count
        ));

        if ($result['active'] && $moment->user && (int) $moment->user_id !== (int) $user->id) {
            $actorName = $user->full_name ?: ($user->username ?: 'Someone');
            Notification::record(
                'pulse_moment_reaction',
                $moment->user,
                'PULSE reaction',
                $actorName.' reacted to your PULSE moment.',
                $moment->event ?: $moment,
                $user,
                [
                    'event_id' => (int) $moment->event_id,
                    'moment_id' => (int) $moment->id,
                    'event_name' => $moment->event?->event_name,
                    'caption' => $moment->caption,
                ]
            );
        }

        return $result;
    }

    public function addComment(PulseMoment $moment, User $user, string $body): PulseMomentComment
    {
        $comment = DB::transaction(function () use ($moment, $user, $body) {
            $row = PulseMomentComment::create([
                'moment_id' => $moment->id,
                'user_id' => $user->id,
                'body' => trim($body),
                'moderation_status' => 'approved',
            ]);

            $moment->increment('comments_count');

            return $row;
        });

        $comment->load('user');
        $fresh = $moment->fresh();

        $this->safeBroadcast(new PulseMomentUpdated(
            $moment->event_id,
            $moment->id,
            (int) $fresh->likes_count,
            (int) $fresh->reactions_count,
            (int) $fresh->comments_count
        ));

        if ($moment->user && (int) $moment->user_id !== (int) $user->id) {
            $actorName = $user->full_name ?: ($user->username ?: 'Someone');
            Notification::record(
                'pulse_moment_comment',
                $moment->user,
                'New PULSE comment',
                $actorName.' commented on your PULSE moment: '.trim($body),
                $moment->event ?: $moment,
                $user,
                [
                    'event_id' => (int) $moment->event_id,
                    'moment_id' => (int) $moment->id,
                    'event_name' => $moment->event?->event_name,
                    'comment' => trim($body),
                ]
            );
        }

        return $comment;
    }

    /**
     * Promote an event moment to public Trends ONLY upon explicit creator consent.
     */
    public function promoteToTrend(PulseMoment $moment, User $creator): Trend
    {
        if ((int) $moment->user_id !== (int) $creator->id) {
            throw new \InvalidArgumentException('Only the creator of this moment can publish it to Trends.');
        }

        if ($moment->promoted_to_trend_id) {
            $existing = Trend::find($moment->promoted_to_trend_id);
            if ($existing) {
                return $existing;
            }
        }

        return DB::transaction(fn () => $this->promoteToTrendInternal($moment, $creator));
    }

    public function remove(PulseMoment $moment, ?User $moderator = null, ?string $reason = null): void
    {
        if ($moderator && (int) $moderator->id !== (int) $moment->user_id) {
            $moment->moderation_status = PulseMoment::MODERATION_REMOVED;
            $moment->moderated_by = $moderator->id;
            $moment->moderation_reason = $reason ? mb_substr($reason, 0, 255) : 'Removed by event organizer';
            $moment->save();
            $moment->delete();

            return;
        }

        Storage::disk('public')->delete($moment->media_path);
        if ($moment->thumbnail_path) {
            Storage::disk('public')->delete($moment->thumbnail_path);
        }
        $moment->delete();
    }

    private function promoteToTrendInternal(PulseMoment $moment, User $creator): Trend
    {
        $event = $moment->event;
        $caption = $moment->caption ?: ($event ? "Live from {$event->event_name}" : 'Event moment');

        $trend = Trend::create([
            'user_id' => $creator->id,
            'event_id' => $moment->event_id,
            'caption' => $caption,
            'location' => $event?->venue ?: $event?->location,
            'image' => $moment->media_path,
        ]);

        $trend->media()->create([
            'path' => $moment->media_path,
            'type' => $moment->media_type,
            'order' => 1,
        ]);

        $moment->promoted_to_trend_id = $trend->id;
        $moment->save();

        return $trend;
    }

    private function safeBroadcast(object $event): void
    {
        try {
            broadcast($event);
        } catch (\Throwable $e) {
            Log::debug('PulseMoment broadcast skipped', ['error' => $e->getMessage()]);
        }
    }
}
