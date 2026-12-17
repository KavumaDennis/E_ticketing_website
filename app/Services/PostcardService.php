<?php

namespace App\Services;

use App\Models\Hashtag;
use App\Models\MemoryMedia;
use App\Models\Postcard;
use App\Models\PostcardMedia;
use App\Models\TicketPurchase;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Single source of truth for Postcard creation, media and visibility rules.
 *
 * The mobile API, the web dashboard and the legacy /posts and /experiences
 * compatibility endpoints all delegate here so their validation cannot drift.
 */
class PostcardService
{
    public const MAX_MEDIA = 4;

    public const MAX_CAPTION_LENGTH = 2000;

    /**
     * @param  array{caption?: ?string, event_id?: ?int, place_id?: ?int, privacy?: ?string, is_recap?: bool, kind?: string, location?: ?string}  $data
     * @param  UploadedFile[]  $files
     */
    public function create(User $user, array $data, array $files = []): Postcard
    {
        $kind = $data['kind'] ?? Postcard::KIND_POSTCARD;

        if (! in_array($kind, [Postcard::KIND_POSTCARD, Postcard::KIND_EXPERIENCE], true)) {
            $kind = Postcard::KIND_POSTCARD;
        }

        $caption = isset($data['caption']) ? trim((string) $data['caption']) : '';
        $caption = $caption === '' ? null : $caption;
        $isRecap = (bool) ($data['is_recap'] ?? false);
        $eventId = $data['event_id'] ?? null;

        if ($caption === null && $files === []) {
            throw new \InvalidArgumentException('Add a caption or media.');
        }

        if ($isRecap && empty($eventId)) {
            throw new \InvalidArgumentException('Recaps must link an event.');
        }

        $postcard = DB::transaction(function () use ($user, $kind, $caption, $data, $files, $isRecap, $eventId) {
            $now = now();

            $postcard = Postcard::create([
                'user_id' => $user->id,
                'event_id' => $eventId,
                'place_id' => $data['place_id'] ?? null,
                'kind' => $kind,
                'caption' => $caption,
                'privacy' => $this->normalizePrivacy($data['privacy'] ?? null),
                'is_recap' => $isRecap,
                'verified_attendance' => $isRecap && $eventId ? $this->hasAttendedEvent($user, (int) $eventId) : false,
                'location' => $data['location'] ?? null,
                'published_at' => $now,
                'expires_at' => $kind === Postcard::KIND_EXPERIENCE
                    ? $now->copy()->addHours(Postcard::EXPERIENCE_LIFETIME_HOURS)
                    : $now->copy()->addMinutes(Postcard::LIFETIME_MINUTES),
            ]);

            $this->storeFiles($postcard, $files, $kind);
            $this->syncHashtags($postcard);

            return $postcard;
        });

        RewardEngine::evaluatePostcard($user, $postcard);

        return $postcard;
    }

    /**
     * @param  array{caption?: ?string, event_id?: ?int, place_id?: ?int, privacy?: ?string, is_recap?: bool, location?: ?string}  $data
     * @param  UploadedFile[]  $files
     */
    public function update(Postcard $postcard, array $data, array $files = []): Postcard
    {
        return DB::transaction(function () use ($postcard, $data, $files) {
            $attributes = [];

            if (array_key_exists('caption', $data)) {
                $caption = trim((string) $data['caption']);
                $attributes['caption'] = $caption === '' ? null : $caption;
            }

            if (array_key_exists('privacy', $data)) {
                $attributes['privacy'] = $this->normalizePrivacy($data['privacy']);
            }

            if (array_key_exists('event_id', $data)) {
                $attributes['event_id'] = $data['event_id'];
            }

            if (array_key_exists('place_id', $data)) {
                $attributes['place_id'] = $data['place_id'];
            }

            if (array_key_exists('location', $data)) {
                $attributes['location'] = $data['location'];
            }

            if (array_key_exists('is_recap', $data)) {
                $attributes['is_recap'] = (bool) $data['is_recap'];
            }

            $postcard->fill($attributes);
            $postcard->verified_attendance = $postcard->is_recap && $postcard->event_id
                ? $this->hasAttendedEvent($postcard->user, (int) $postcard->event_id)
                : false;
            $postcard->save();

            if ($files !== []) {
                $this->storeFiles($postcard, $files, $postcard->kind);
            }

            $this->syncHashtags($postcard);

            return $postcard;
        });
    }

    /**
     * @param  UploadedFile[]  $files
     */
    public function addMedia(Postcard $postcard, array $files): void
    {
        $this->storeFiles($postcard, $files, $postcard->kind);
    }

    public function removeMedia(Postcard $postcard, PostcardMedia $media): void
    {
        if ((int) $media->postcard_id !== (int) $postcard->id) {
            throw new \InvalidArgumentException('Media does not belong to this postcard.');
        }

        if (! $this->mediaReferencedByMemory($media)) {
            Storage::disk('public')->delete($media->path);
        }

        $media->delete();

        $this->reorderMedia($postcard);
    }

    public function delete(Postcard $postcard): void
    {
        foreach ($postcard->media as $media) {
            // A Memory may still display this file; keep the bytes until the
            // memory is deleted or unlinks the postcard.
            if (! $this->mediaReferencedByMemory($media)) {
                Storage::disk('public')->delete($media->path);
            }
            $media->delete();
        }

        $hashtags = $postcard->hashtags()->get();
        $postcard->hashtags()->detach();
        $postcard->delete();

        $this->refreshHashtagCounts($hashtags);
    }

    public function canView(Postcard $postcard, ?User $viewer): bool
    {
        if ($postcard->privacy === 'public') {
            return true;
        }

        if (! $viewer) {
            return false;
        }

        if ((int) $postcard->user_id === (int) $viewer->id) {
            return true;
        }

        return $postcard->privacy === 'followers' && $viewer->isFollowing($postcard->user_id);
    }

    /**
     * Paid purchases are the platform's existing attendance signal (the
     * Memories endpoint already treats them as attended events).
     */
    public function hasAttendedEvent(User $user, int $eventId): bool
    {
        return TicketPurchase::where('user_id', $user->id)
            ->where('event_id', $eventId)
            ->where('status', 'paid')
            ->exists();
    }

    public function syncHashtags(Postcard $postcard): void
    {
        $tags = Hashtag::extract((string) ($postcard->caption ?? ''));

        $ids = [];
        foreach ($tags as $tag) {
            $ids[] = Hashtag::firstOrCreate(['tag' => $tag])->id;
        }

        $previous = $postcard->hashtags()->get();
        $postcard->hashtags()->sync($ids);

        $this->refreshHashtagCounts($previous->merge($postcard->hashtags()->get())->unique('id'));
    }

    public function refreshHashtagCounts(iterable $hashtags): void
    {
        foreach ($hashtags as $hashtag) {
            if (! $hashtag instanceof Hashtag) {
                continue;
            }

            $hashtag->refreshUsagesCount();
        }
    }

    private function normalizePrivacy(?string $privacy): string
    {
        $privacy = $privacy ?: 'public';

        return in_array($privacy, Postcard::PRIVACY, true) ? $privacy : 'public';
    }

    /**
     * @param  UploadedFile[]  $files
     */
    private function storeFiles(Postcard $postcard, array $files, string $kind): void
    {
        $files = array_values(array_filter($files, fn ($file) => $file instanceof UploadedFile));

        if ($files === []) {
            return;
        }

        $existing = (int) $postcard->media()->count();
        $limit = $kind === Postcard::KIND_EXPERIENCE ? 1 : self::MAX_MEDIA;
        $remaining = max(0, $limit - $existing);

        $order = (int) $postcard->media()->max('order');

        foreach (array_slice($files, 0, $remaining) as $file) {
            $path = $file->store('postcards', 'public');
            $mime = (string) $file->getMimeType();

            $postcard->media()->create([
                'path' => $path,
                'type' => str_contains($mime, 'video') ? 'video' : 'image',
                'order' => ++$order,
            ]);
        }
    }

    private function mediaReferencedByMemory(PostcardMedia $media): bool
    {
        return MemoryMedia::where('postcard_media_id', $media->id)
            ->orWhere('path', $media->path)
            ->exists();
    }

    private function reorderMedia(Postcard $postcard): void
    {
        $postcard->media()->get()->each(function (PostcardMedia $media, int $index) {
            if ((int) $media->order !== $index) {
                $media->update(['order' => $index]);
            }
        });
    }
}
