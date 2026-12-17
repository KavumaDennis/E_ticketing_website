<?php

namespace App\Http\Resources;

use App\Models\TicketGiftOrder;
use App\Models\TicketPurchase;
use App\Models\User;

class GiftOrderResource
{
    public static function one(?TicketGiftOrder $order, ?User $viewer = null): ?array
    {
        if (! $order) {
            return null;
        }

        $gifter = $order->relationLoaded('gifter') ? $order->gifter : $order->gifter()->first();
        $recipient = $order->relationLoaded('recipient') ? $order->recipient : $order->recipient()->first();
        $purchases = $order->relationLoaded('purchases')
            ? $order->purchases
            : $order->purchases()->with(['event', 'tickets.event', 'wishlistItem'])->get();

        $isGifter = $viewer !== null && (int) $order->gifter_id === (int) $viewer->id;
        $isRevealed = $order->revealed_at !== null;
        $hideGifter = $order->is_anonymous && ! $isGifter && ! $isRevealed;

        return [
            'id' => (int) $order->id,
            'uuid' => (string) $order->uuid,
            'status' => (string) $order->status,
            'message' => $order->message,
            'is_anonymous' => (bool) $order->is_anonymous,
            'reveal_at_checkin' => (bool) $order->reveal_at_checkin,
            'is_revealed' => $isRevealed,
            'revealed_at' => optional($order->revealed_at)->toIso8601String(),
            'thank_you_note' => $order->thank_you_note,
            'thanked_at' => optional($order->thanked_at)->toIso8601String(),
            'gifter' => $hideGifter ? null : UserResource::public($gifter),
            'recipient' => UserResource::public($recipient),
            'base_total' => (float) $order->base_total,
            'service_fee' => (float) $order->service_fee,
            'total' => (float) $order->total,
            'currency' => (string) $order->currency,
            'tx_ref' => (string) $order->external_id,
            'tokens_applied' => (int) $order->tokens_applied,
            'tokens_awarded' => $isGifter ? (int) $order->tokens_awarded : 0,
            'paid_at' => optional($order->paid_at)->toIso8601String(),
            'created_at' => optional($order->created_at)->toIso8601String(),
            'items' => $purchases->map(function (TicketPurchase $purchase) use ($isGifter) {
                return [
                    'purchase_id' => (int) $purchase->id,
                    'event' => $purchase->event ? EventResource::summaryOnly($purchase->event) : null,
                    'wishlist_item_id' => $purchase->wishlist_item_id ? (int) $purchase->wishlist_item_id : null,
                    'ticket_type' => (string) $purchase->ticket_type,
                    'quantity' => (int) $purchase->quantity,
                    'total' => (float) $purchase->total,
                    'currency' => (string) $purchase->currency,
                    'status' => (string) $purchase->status,
                    'tickets' => $purchase->status === 'paid' && ! $isGifter
                        ? TicketResource::many($purchase->tickets->all())
                        : [],
                ];
            })->values()->all(),
        ];
    }

    public static function many(iterable $orders, ?User $viewer = null): array
    {
        return array_values(array_filter(array_map(
            fn ($order) => static::one($order, $viewer),
            iterator_to_array($orders)
        )));
    }
}
