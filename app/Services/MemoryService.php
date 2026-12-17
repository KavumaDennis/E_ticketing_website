<?php

namespace App\Services;

use App\Models\Memory;
use App\Models\MemoryMedia;
use App\Models\Notification;
use App\Models\Postcard;
use App\Models\PostcardMedia;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Single source of truth for durable Memories: ownership, Squad collaborators,
 * intent validation, linked Postcards, pinning, and storage cleanup.
 */
class MemoryService
{
    public function __construct(private readonly PostcardService $postcards)
    {
    }

    /**
     * @param  array{intent: string, event_id?: ?int, title?: ?string, note?: ?string, privacy?: ?string, memory_date?: ?string, is_pinned?: ?bool}  $data
     * @param  UploadedFile[]  $files
     * @param  array<int|string>  $postcardIds
     * @param  array<int|string>  $collaboratorIds
     */
    public function create(
        User $user,
        array $data,
        array $files = [],
        array $postcardIds = [],
        array $collaboratorIds = []
    ): Memory {
        $intent = $data['intent'] ?? Memory::INTENT_FREEFORM;
        $eventId = isset($data['event_id']) && $data['event_id'] !== '' ? (int) $data['event_id'] : null;
        $title = $this->clean($data['title'] ?? null);
        $note = $this->clean($data['note'] ?? null);
        $files = $this->onlyFiles($files);

        if ($intent === Memory::INTENT_EVENT_RECAP) {
            if (! $eventId) {
                throw new \InvalidArgumentException('Choose the event this memory recaps.');
            }
            if (! $this->postcards->hasAttendedEvent($user, $eventId)) {
                throw new \InvalidArgumentException('You can only create a memory for events you attended.');
            }
        }

        $postcards = $this->ownedPostcards($user, $postcardIds);

        if ($intent === Memory::INTENT_POSTCARD && $postcards->isEmpty()) {
            throw new \InvalidArgumentException('Choose at least one of your postcards.');
        }

        if (
            $intent === Memory::INTENT_FREEFORM
            && $title === null
            && $note === null
            && $files === []
            && $postcards->isEmpty()
        ) {
            throw new \InvalidArgumentException('Add a title, a note, media or a postcard.');
        }

        return DB::transaction(function () use ($user, $intent, $eventId, $title, $note, $data, $files, $postcards, $collaboratorIds) {
            $attrs = [
                'user_id' => $user->id,
                'event_id' => $eventId,
                'intent' => $intent,
                'title' => $title,
                'note' => $note,
                'privacy' => $this->normalizePrivacy($data['privacy'] ?? null),
                'memory_date' => $data['memory_date'] ?? null,
            ];
            if (Memory::hasPinnedColumn() && isset($data['is_pinned'])) {
                $attrs['is_pinned'] = (bool) $data['is_pinned'];
            }

            $memory = Memory::create($attrs);

            $this->storeFiles($memory, $files);
            $this->attachPostcards($memory, $postcards);

            if ($collaboratorIds !== []) {
                $this->syncCollaborators($memory, $collaboratorIds, $user, replace: false);
            }

            return $memory;
        });
    }

    /**
     * @param  array{event_id?: ?int, title?: ?string, note?: ?string, privacy?: ?string, memory_date?: ?string, collaborator_ids?: array<int|string>}  $data
     * @param  UploadedFile[]  $files
     */
    public function update(Memory $memory, array $data, array $files = []): Memory
    {
        return DB::transaction(function () use ($memory, $data, $files) {
            $attributes = [];

            if (array_key_exists('title', $data)) {
                $attributes['title'] = $this->clean($data['title']);
            }

            if (array_key_exists('note', $data)) {
                $attributes['note'] = $this->clean($data['note']);
            }

            if (array_key_exists('privacy', $data)) {
                $attributes['privacy'] = $this->normalizePrivacy($data['privacy']);
            }

            if (array_key_exists('memory_date', $data)) {
                $attributes['memory_date'] = $data['memory_date'] ?: null;
            }

            if (array_key_exists('event_id', $data)) {
                $eventId = $data['event_id'] !== null && $data['event_id'] !== '' ? (int) $data['event_id'] : null;

                if (
                    $eventId
                    && $memory->intent === Memory::INTENT_EVENT_RECAP
                    && ! $this->postcards->hasAttendedEvent($memory->user, $eventId)
                ) {
                    throw new \InvalidArgumentException('You can only link events you attended.');
                }

                $attributes['event_id'] = $eventId;
            }

            $memory->fill($attributes)->save();
            $this->storeFiles($memory, $this->onlyFiles($files));

            if (array_key_exists('collaborator_ids', $data) && is_array($data['collaborator_ids'])) {
                $this->syncCollaborators($memory, $data['collaborator_ids'], $memory->user, replace: true);
            }

            return $memory;
        });
    }

    /**
     * @param  array<int|string>  $userIds
     */
    public function syncCollaborators(Memory $memory, array $userIds, User $actor, bool $replace = false): void
    {
        if (! Memory::hasCollaboratorsTable()) {
            return;
        }

        $cleanIds = array_values(array_unique(array_filter(
            array_map('intval', $userIds),
            fn (int $id) => $id > 0 && $id !== (int) $memory->user_id
        )));
        $cleanIds = array_slice($cleanIds, 0, Memory::MAX_COLLABORATORS);

        $existingIds = array_map('intval', $memory->collaborators()->pluck('users.id')->all());

        if ($replace) {
            $memory->collaborators()->sync($cleanIds);
        } elseif ($cleanIds !== []) {
            $memory->collaborators()->syncWithoutDetaching($cleanIds);
        }

        $newlyAdded = array_values(array_diff($cleanIds, $existingIds));
        if ($newlyAdded === []) {
            return;
        }

        $actorName = trim(($actor->first_name ?? '').' '.($actor->last_name ?? '')) ?: ($actor->username ?: 'A friend');
        $recipients = User::whereIn('id', $newlyAdded)->get();
        foreach ($recipients as $recipient) {
            if ($recipient->hasBlocked($actor->id) || $actor->hasBlocked($recipient->id)) {
                $memory->collaborators()->detach($recipient->id);
                continue;
            }
            Notification::record(
                'memory_tagged',
                $recipient,
                'Squad Memory',
                $actorName.' tagged you in a Squad Memory — add your clips!',
                $memory,
                $actor,
                [
                    'memory_id' => (int) $memory->id,
                    'owner_id' => (int) $memory->user_id,
                    'title' => $memory->title,
                    'image' => $memory->first_media_url ?: null,
                ]
            );
        }
    }

    /**
     * @param  UploadedFile[]  $files
     */
    public function addMedia(Memory $memory, array $files): void
    {
        $this->storeFiles($memory, $this->onlyFiles($files));
    }

    public function removeMedia(Memory $memory, MemoryMedia $media): void
    {
        if ((int) $media->memory_id !== (int) $memory->id) {
            throw new \InvalidArgumentException('Media does not belong to this memory.');
        }

        if ($media->postcard_media_id !== null) {
            throw new \InvalidArgumentException('This media comes from a linked postcard. Unlink the postcard instead.');
        }

        if (! $this->fileUsedElsewhere($media->path, (int) $media->id)) {
            Storage::disk('public')->delete($media->path);
        }

        $media->delete();
        $this->reorderMedia($memory);
    }

    /**
     * @param  array<int|string>  $postcardIds
     */
    public function linkPostcards(Memory $memory, array $postcardIds): Memory
    {
        $postcards = $this->ownedPostcards($memory->user, $postcardIds);
        $this->attachPostcards($memory, $postcards);

        return $memory;
    }

    public function unlinkPostcard(Memory $memory, Postcard $postcard): void
    {
        $linked = $memory->postcards()->whereKey($postcard->id)->exists();

        if (! $linked) {
            throw new \InvalidArgumentException('That postcard is not linked to this memory.');
        }

        $mediaIds = $postcard->media()->pluck('id')->all();

        if ($mediaIds !== []) {
            $memory->media()->whereIn('postcard_media_id', $mediaIds)->delete();
        }

        $memory->postcards()->detach($postcard->id);
        $this->reorderMedia($memory);
    }

    public function delete(Memory $memory): void
    {
        DB::transaction(function () use ($memory) {
            foreach ($memory->media as $media) {
                if ($media->postcard_media_id === null && ! $this->fileUsedElsewhere($media->path, (int) $media->id)) {
                    Storage::disk('public')->delete($media->path);
                }
                $media->delete();
            }

            if (Memory::hasCollaboratorsTable()) {
                $memory->collaborators()->detach();
            }
            $memory->postcards()->detach();
            $memory->delete();
        });
    }

    public function canContribute(Memory $memory, ?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if ((int) $memory->user_id === (int) $user->id) {
            return true;
        }
        if (Memory::hasCollaboratorsTable()) {
            return $memory->collaborators()->where('users.id', $user->id)->exists();
        }

        return false;
    }

    public function canView(Memory $memory, ?User $viewer): bool
    {
        if ($memory->privacy === 'public') {
            return true;
        }

        if (! $viewer) {
            return false;
        }

        if ((int) $memory->user_id === (int) $viewer->id) {
            return true;
        }

        if (Memory::hasCollaboratorsTable() && $memory->collaborators()->where('users.id', $viewer->id)->exists()) {
            return true;
        }

        return $memory->privacy === 'followers' && $viewer->isFollowing($memory->user_id);
    }

    /**
     * @param  array<int|string>  $ids
     * @return Collection<int, Postcard>
     */
    private function ownedPostcards(User $user, array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', array_filter(
            $ids,
            fn ($id) => is_numeric($id) && (int) $id > 0
        ))));

        if ($ids === []) {
            return new Collection();
        }

        $postcards = Postcard::withTrashed()
            ->with('media')
            ->whereIn('id', $ids)
            ->where('user_id', $user->id)
            ->get();

        if ($postcards->count() !== count($ids)) {
            throw new \InvalidArgumentException('One or more postcards are not yours.');
        }

        return $postcards;
    }

    /**
     * @param  Collection<int, Postcard>  $postcards
     */
    private function attachPostcards(Memory $memory, Collection $postcards): void
    {
        if ($postcards->isEmpty()) {
            return;
        }

        $existing = $memory->postcards()->pluck('postcards.id')->all();
        $memory->postcards()->syncWithoutDetaching($postcards->pluck('id')->all());

        foreach ($postcards as $postcard) {
            if (in_array($postcard->id, $existing, true)) {
                continue;
            }

            $postcard->loadMissing('media');
            $order = (int) $memory->media()->max('order');

            foreach ($postcard->media as $media) {
                $memory->media()->firstOrCreate(
                    ['postcard_media_id' => $media->id],
                    ['path' => $media->path, 'type' => $media->type, 'order' => ++$order]
                );
            }
        }
    }

    /**
     * @param  UploadedFile[]  $files
     */
    private function storeFiles(Memory $memory, array $files): void
    {
        if ($files === []) {
            return;
        }

        $existing = (int) $memory->media()->count();
        $remaining = max(0, Memory::MAX_MEDIA - $existing);
        $order = (int) $memory->media()->max('order');

        foreach (array_slice($files, 0, $remaining) as $file) {
            $path = $file->store('memories', 'public');
            $mime = (string) $file->getMimeType();

            $memory->media()->create([
                'path' => $path,
                'type' => str_contains($mime, 'video') ? 'video' : 'image',
                'order' => ++$order,
            ]);
        }
    }

    private function fileUsedElsewhere(string $path, int $excludeMemoryMediaId): bool
    {
        return PostcardMedia::where('path', $path)->exists()
            || MemoryMedia::where('path', $path)->where('id', '!=', $excludeMemoryMediaId)->exists();
    }

    private function reorderMedia(Memory $memory): void
    {
        $memory->media()->get()->each(function (MemoryMedia $media, int $index) {
            if ((int) $media->order !== $index) {
                $media->update(['order' => $index]);
            }
        });
    }

    private function clean(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    /**
     * @param  UploadedFile[]  $files
     * @return UploadedFile[]
     */
    private function onlyFiles(array $files): array
    {
        return array_values(array_filter($files, fn ($file) => $file instanceof UploadedFile));
    }

    private function normalizePrivacy(?string $privacy): string
    {
        $privacy = $privacy ?: 'followers';

        return in_array($privacy, Memory::PRIVACY, true) ? $privacy : 'followers';
    }
}
