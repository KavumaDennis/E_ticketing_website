<?php

namespace App\Http\Resources;

use App\Models\Message;
use Illuminate\Support\Facades\URL;

class MessageResource
{
    /**
     * How long a private-disk attachment URL stays valid. Long enough for a conversation
     * to be read in one sitting, short enough that a leaked link stops working the same day.
     */
    private const ATTACHMENT_URL_TTL_HOURS = 6;

    public static function one(?Message $message, ?\App\Models\User $viewer = null): ?array
    {
        if (! $message) {
            return null;
        }

        $attachments = $message->relationLoaded('attachments')
            ? $message->attachments
            : $message->attachments()->get();

        $reactions = [];
        if ($message->relationLoaded('reactions')) {
            $reactions = $message->reactions
                ->groupBy('emoji')
                ->map(fn ($items, $emoji) => [
                    'emoji' => (string) $emoji,
                    'count' => $items->count(),
                    'reacted' => (bool) ($viewer && $items->contains(fn ($r) => (int) $r->user_id === (int) $viewer->id)),
                ])->values()->all();
        }

        $readBy = $message->relationLoaded('reads')
            ? $message->reads->pluck('user_id')->all()
            : $message->reads()->pluck('user_id')->all();

        $deliveries = $message->relationLoaded('deliveries')
            ? $message->deliveries->pluck('user_id')->all()
            : $message->deliveries()->pluck('user_id')->all();

        $event = $message->relationLoaded('event') ? $message->event : $message->event()->first();
        $pulseStream = $message->pulse_stream_id
            ? ($message->relationLoaded('pulseStream') ? $message->pulseStream : $message->pulseStream()->with(['user', 'event'])->first())
            : null;
        $pulseMoment = $message->pulse_moment_id
            ? ($message->relationLoaded('pulseMoment') ? $message->pulseMoment : $message->pulseMoment()->with(['user', 'event'])->first())
            : null;
        $replyTo = $message->relationLoaded('replyTo') ? $message->replyTo : $message->replyTo()->first();

        return [
            'id' => $message->id,
            'conversation_id' => $message->conversation_id,
            'sender' => UserResource::one($message->relationLoaded('sender') ? $message->sender : $message->sender()->first()),
            'body' => $message->body,
            'type' => $message->type,
            'attachments' => array_values(array_map(function ($attachment) use ($message, $viewer) {
                return [
                    'id' => $attachment->id,
                    'type' => $attachment->type,
                    'kind' => self::kind($attachment->type, $message->type),
                    'size' => (int) $attachment->size,
                    'name' => $attachment->name ?: basename((string) $attachment->path),
                    'duration' => $attachment->duration_seconds !== null ? (int) $attachment->duration_seconds : null,
                    'width' => $attachment->width ?: null,
                    'height' => $attachment->height ?: null,
                    'waveform' => is_array($attachment->waveform) ? array_values($attachment->waveform) : null,
                    // Attachments live on the private disk, so asset('storage/…') never resolved.
                    'url' => self::attachmentUrl($attachment, $viewer),
                ];
            }, $attachments->all())),
            'event' => $event ? EventResource::summaryOnly($event) : null,
            'pulse_stream' => $pulseStream ? PulseStreamResource::one($pulseStream, $viewer) : null,
            'pulse_moment' => $pulseMoment ? PulseMomentResource::one($pulseMoment, $viewer) : null,
            'reply_to' => $replyTo ? [
                'id' => $replyTo->id,
                'type' => $replyTo->type,
                'body' => self::excerpt($replyTo),
                'sender' => UserResource::public($replyTo->relationLoaded('sender') ? $replyTo->sender : $replyTo->sender()->first()),
            ] : null,
            'location' => self::location($message),
            'gift_reveal' => self::giftReveal($message),
            'delivery_status' => self::deliveryStatus($message, $viewer, $readBy, $deliveries),
            'reactions' => $reactions,
            'read_by' => $readBy,
            'created_at' => optional($message->created_at)->toIso8601String(),
        ];
    }

    public static function many(iterable $messages, ?\App\Models\User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($message) => static::one($message, $viewer),
            iterator_to_array($messages)
        )));
    }

    /**
     * sent | delivered | seen for the viewer's own messages; incoming bubbles only ever need
     * 'received', which is what the client renders without a tick.
     */
    private static function deliveryStatus(Message $message, ?\App\Models\User $viewer, array $readBy, array $deliveries): string
    {
        if (! $viewer || (int) $message->sender_id !== (int) $viewer->id) {
            return 'received';
        }

        $seenByOthers = array_filter($readBy, fn ($id) => (int) $id !== (int) $viewer->id);
        if ($seenByOthers) {
            return 'seen';
        }

        $deliveredToOthers = array_filter($deliveries, fn ($id) => (int) $id !== (int) $viewer->id);

        return $deliveredToOthers ? 'delivered' : 'sent';
    }

    /**
     * The sender's declared message type wins: a recording posted as 'voice' must get the
     * voice bubble even when the container's mime says video/webm.
     */
    private static function kind(?string $mime, string $messageType): string
    {
        $mime = (string) $mime;

        return match (true) {
            $messageType === 'voice' => 'voice',
            $messageType === 'image' => 'image',
            $messageType === 'video' => 'video',
            str_starts_with($mime, 'image/') => 'image',
            str_starts_with($mime, 'video/') => 'video',
            str_starts_with($mime, 'audio/') => 'voice',
            default => 'document',
        };
    }

    private static function location(Message $message): ?array
    {
        if ($message->type !== 'location' || ! is_string($message->body)) {
            return null;
        }

        $decoded = json_decode($message->body, true);
        if (! is_array($decoded)) {
            return null;
        }

        return [
            'latitude' => isset($decoded['latitude']) ? (float) $decoded['latitude'] : null,
            'longitude' => isset($decoded['longitude']) ? (float) $decoded['longitude'] : null,
            'label' => $decoded['label'] ?? null,
        ];
    }

    private static function giftReveal(Message $message): ?array
    {
        if ($message->type !== 'gift_reveal' || ! is_string($message->body)) {
            return null;
        }

        $decoded = json_decode($message->body, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** The quoted line inside a reply bubble: media messages have no text body, so name the media instead. */
    private static function excerpt(Message $replyTo): string
    {
        $body = trim((string) $replyTo->body);
        if ($replyTo->type === 'location') {
            return 'Location';
        }
        if ($replyTo->type === 'gift_reveal') {
            return '🎁 Gift Ticket Reveal';
        }

        if ($body !== '') {
            return mb_substr($body, 0, 160);
        }

        return match ($replyTo->type) {
            'image' => 'Photo',
            'video' => 'Video',
            'voice' => 'Voice note',
            'document' => 'Document',
            'event_recommendation' => 'Event recommendation',
            'pulse_stream_share' => 'PULSE livestream',
            'pulse_moment_share' => 'PULSE moment',
            default => 'Message',
        };
    }

    private static function attachmentUrl($attachment, ?\App\Models\User $viewer): ?string
    {
        if (! $attachment) {
            return null;
        }

        return URL::temporarySignedRoute(
            'api.v1.message-attachments.content',
            now()->addHours(self::ATTACHMENT_URL_TTL_HOURS),
            ['attachment' => $attachment->id, 'viewer' => $viewer?->id ?? 0]
        );
    }
}
