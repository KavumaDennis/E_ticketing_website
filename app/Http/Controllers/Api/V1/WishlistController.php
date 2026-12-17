<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\GiftOrderResource;
use App\Http\Resources\WishlistItemResource;
use App\Models\Event;
use App\Models\EventWishlistItem;
use App\Models\TicketGiftOrder;
use App\Models\User;
use App\Services\WishlistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use RuntimeException;

class WishlistController extends ApiController
{
    public function __construct(private readonly WishlistService $wishlist)
    {
    }

    /**
     * GET /api/v1/wishlist
     * Authenticated user's own event wish list.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = EventWishlistItem::where('user_id', $user->id)
            ->with(['user', 'event.organizer', 'event.media', 'fulfilledBy', 'pool.contributions'])
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->latest();

        if ($request->query('status') === 'active') {
            $query->where('status', EventWishlistItem::STATUS_ACTIVE);
        } elseif ($request->query('status') === 'fulfilled') {
            $query->where('status', EventWishlistItem::STATUS_FULFILLED);
        }

        $items = $query->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($items, 'Wish list retrieved.', [
            'items' => WishlistItemResource::many($items->items(), $user),
        ]);
    }

    /**
     * POST /api/v1/wishlist
     * Add (or update) an event & preferred ticket tier on the user's wish list.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'event_id' => ['required', 'integer', Rule::exists('events', 'id')],
            'preferred_ticket_type' => ['nullable', Rule::in(['regular', 'vip', 'vvip'])],
            'desired_quantity' => ['nullable', 'integer', 'min:1', 'max:5'],
            'note' => ['nullable', 'string', 'max:280'],
            'occasion_type' => ['nullable', Rule::in(EventWishlistItem::OCCASIONS)],
            'celebration_date' => ['nullable', 'date'],
            'visibility' => ['nullable', Rule::in(EventWishlistItem::VISIBILITIES)],
        ]);

        $event = Event::findOrFail($validated['event_id']);

        try {
            $item = $this->wishlist->upsertItem($request->user(), $event, $validated);
        } catch (InvalidArgumentException $e) {
            return $this->unprocessable($e->getMessage());
        }

        return $this->ok('Event added to your wish list.', [
            'item' => WishlistItemResource::one($item, $request->user()),
        ], 201);
    }

    /**
     * PUT /api/v1/wishlist/{item}
     */
    public function update(Request $request, EventWishlistItem $item): JsonResponse
    {
        $this->abortUnless((int) $item->user_id === (int) $request->user()->id, 'You can only edit your own wish list.');

        $validated = $request->validate([
            'preferred_ticket_type' => ['sometimes', Rule::in(['regular', 'vip', 'vvip'])],
            'desired_quantity' => ['sometimes', 'integer', 'min:1', 'max:5'],
            'note' => ['sometimes', 'nullable', 'string', 'max:280'],
            'occasion_type' => ['sometimes', 'nullable', Rule::in(EventWishlistItem::OCCASIONS)],
            'celebration_date' => ['sometimes', 'nullable', 'date'],
            'visibility' => ['sometimes', Rule::in(EventWishlistItem::VISIBILITIES)],
        ]);

        if (isset($validated['preferred_ticket_type']) && $item->event && ! $item->event->isTierConfigured($validated['preferred_ticket_type'])) {
            return $this->unprocessable(strtoupper($validated['preferred_ticket_type']).' tickets are not offered for this event.');
        }

        $item->fill($validated);
        if ((int) $item->fulfilled_quantity < (int) $item->desired_quantity) {
            $item->status = EventWishlistItem::STATUS_ACTIVE;
        }
        $item->save();

        return $this->ok('Wish list item updated.', [
            'item' => WishlistItemResource::one($item->fresh(['user', 'event.organizer', 'event.media', 'fulfilledBy', 'pool.contributions']), $request->user()),
        ]);
    }

    /**
     * DELETE /api/v1/wishlist/{item}
     */
    public function destroy(Request $request, EventWishlistItem $item): JsonResponse
    {
        $this->abortUnless((int) $item->user_id === (int) $request->user()->id, 'You can only remove items from your own wish list.');

        $item->delete();

        return $this->ok('Removed from your wish list.');
    }

    /**
     * GET /api/v1/wishlist/friends
     * Upcoming wish list items from people the signed-in user follows.
     */
    public function friends(Request $request): JsonResponse
    {
        $viewer = $request->user();
        $items = $this->wishlist->friendsFeed($viewer, (int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($items, 'Friends wish lists retrieved.', [
            'items' => WishlistItemResource::many($items->items(), $viewer),
        ]);
    }

    /**
     * GET /api/v1/users/{user}/wishlist
     * View a specific user's wish list (enforcing visibility & block rules).
     */
    public function forUser(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user();
        $allowedVisibilities = WishlistService::allowedVisibilitiesFor($user, $viewer);

        if (empty($allowedVisibilities)) {
            return $this->ok('Wish list retrieved.', [
                'items' => [],
                'can_view' => false,
            ]);
        }

        $query = EventWishlistItem::where('user_id', $user->id)
            ->whereIn('visibility', $allowedVisibilities)
            ->whereHas('event', fn ($q) => $q->upcoming())
            ->with(['user', 'event.organizer', 'event.media', 'fulfilledBy', 'pool.contributions'])
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->latest();

        $items = $query->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($items, 'User wish list retrieved.', [
            'items' => WishlistItemResource::many($items->items(), $viewer),
            'can_view' => true,
        ]);
    }

    /**
     * POST /api/v1/wishlist/gifts/quote
     * Quote gifting 1 or more events (wished events and/or extra events) to a friend in one order.
     */
    public function quoteGift(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'recipient_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'items' => ['required', 'array', 'min:1', 'max:10'],
            'items.*.event_id' => ['required', 'integer', Rule::exists('events', 'id')],
            'items.*.ticket_type' => ['nullable', Rule::in(['regular', 'vip', 'vvip'])],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:10'],
            'items.*.wishlist_item_id' => ['nullable', 'integer', Rule::exists('event_wishlist_items', 'id')],
            'currency' => ['nullable', 'string', 'max:5'],
            'tokens_to_apply' => ['nullable', 'integer', 'min:0'],
        ]);

        $recipient = User::findOrFail($validated['recipient_id']);

        try {
            $quote = $this->wishlist->quoteGiftOrder(
                $request->user(),
                $recipient,
                $validated['items'],
                $validated['currency'] ?? null,
                isset($validated['tokens_to_apply']) ? (int) $validated['tokens_to_apply'] : null
            );
        } catch (InvalidArgumentException $e) {
            return $this->unprocessable($e->getMessage());
        }

        unset($quote['_resolved'], $quote['_fx'], $quote['_base_currency']);

        return $this->ok('Gift quote calculated.', [
            'quote' => $quote,
        ]);
    }

    /**
     * POST /api/v1/wishlist/gifts/checkout
     * Initialize Flutterwave checkout (or complete free/100%-token order) for a surprise ticket gift bundle.
     */
    public function checkoutGift(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'recipient_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'items' => ['required', 'array', 'min:1', 'max:10'],
            'items.*.event_id' => ['required', 'integer', Rule::exists('events', 'id')],
            'items.*.ticket_type' => ['nullable', Rule::in(['regular', 'vip', 'vvip'])],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:10'],
            'items.*.wishlist_item_id' => ['nullable', 'integer', Rule::exists('event_wishlist_items', 'id')],
            'message' => ['nullable', 'string', 'max:500'],
            'is_anonymous' => ['nullable', 'boolean'],
            'reveal_at_checkin' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email'],
            'name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'currency' => ['nullable', 'string', 'max:5'],
            'tokens_to_apply' => ['nullable', 'integer', 'min:0'],
        ]);

        $recipient = User::findOrFail($validated['recipient_id']);
        $idempotencyKey = trim((string) ($request->header('Idempotency-Key') ?: ($validated['idempotency_key'] ?? '')));

        try {
            $result = $this->wishlist->initializeGiftOrder(
                $request->user(),
                $recipient,
                $validated,
                $idempotencyKey !== '' ? $idempotencyKey : null
            );
        } catch (InvalidArgumentException $e) {
            return $this->unprocessable($e->getMessage());
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => [],
            ], 500);
        }

        return $this->ok(
            $result['gift_order']->isPaid() ? 'Surprise tickets delivered!' : 'Gift payment initialized.',
            [
                'gift_order' => GiftOrderResource::one($result['gift_order'], $request->user()),
                'payment_link' => $result['payment_link'],
            ],
            201
        );
    }

    /**
     * GET /api/v1/wishlist/gifts
     * Sent & received gift history for the signed-in user.
     */
    public function gifts(Request $request): JsonResponse
    {
        $user = $request->user();
        $direction = $request->query('direction', 'all'); // sent | received | all

        $query = TicketGiftOrder::with(['gifter', 'recipient', 'purchases.event', 'purchases.tickets.event'])
            ->latest();

        if ($direction === 'sent') {
            $query->where('gifter_id', $user->id);
        } elseif ($direction === 'received') {
            $query->where('recipient_id', $user->id)->where('status', 'paid');
        } else {
            $query->where(function ($q) use ($user) {
                $q->where('gifter_id', $user->id)
                    ->orWhere(fn ($q2) => $q2->where('recipient_id', $user->id)->where('status', 'paid'));
            });
        }

        $orders = $query->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($orders, 'Gift orders retrieved.', [
            'gifts' => GiftOrderResource::many($orders->items(), $user),
        ]);
    }

    /**
     * GET /api/v1/wishlist/gifts/{giftOrder}
     */
    public function showGift(Request $request, TicketGiftOrder $giftOrder): JsonResponse
    {
        $user = $request->user();
        $isGifter = (int) $giftOrder->gifter_id === (int) $user->id;
        $isRecipient = (int) $giftOrder->recipient_id === (int) $user->id && $giftOrder->isPaid();

        $this->abortUnless($isGifter || $isRecipient, 'You cannot view this gift order.');

        $giftOrder->load(['gifter', 'recipient', 'purchases.event', 'purchases.tickets.event']);

        return $this->ok('Gift order retrieved.', [
            'gift_order' => GiftOrderResource::one($giftOrder, $user),
        ]);
    }

    /**
     * POST /api/v1/wishlist/gifts/{giftOrder}/verify
     */
    public function verifyGift(Request $request, TicketGiftOrder $giftOrder): JsonResponse
    {
        $this->abortUnless((int) $giftOrder->gifter_id === (int) $request->user()->id, 'Only the gift sender can verify this payment.');

        $validated = $request->validate([
            'transaction_id' => ['required', 'string', 'max:64'],
        ]);

        $result = $this->wishlist->verifyAndCompleteGiftOrder($giftOrder, $validated['transaction_id']);

        return $this->ok($result['message'], [
            'status' => $result['status'],
            'provider_verified' => $result['verified'],
            'gift_order' => GiftOrderResource::one($result['gift_order'], $request->user()),
        ]);
    }

    /**
     * POST /api/v1/wishlist/gifts/{giftOrder}/thank
     * Recipient sends a thank-you note back to the gifter.
     */
    public function thankGift(Request $request, TicketGiftOrder $giftOrder): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless((int) $giftOrder->recipient_id === (int) $user->id && $giftOrder->isPaid(), 'Only the recipient of a paid gift can send thanks.');

        $validated = $request->validate([
            'note' => ['required', 'string', 'min:2', 'max:280'],
        ]);

        $giftOrder->update([
            'thank_you_note' => trim($validated['note']),
            'thanked_at' => now(),
        ]);

        $gifter = $giftOrder->gifter;
        if ($gifter) {
            \App\Models\Notification::record(
                'wishlist_gift_thanked',
                $gifter,
                'Your Gift Was Appreciated!',
                ($user->full_name ?: '@'.$user->username).' said thanks: "'.mb_substr($giftOrder->thank_you_note, 0, 120).'"',
                $giftOrder,
                $user,
                ['gift_order_id' => (int) $giftOrder->id],
                'success'
            );
        }

        return $this->ok('Thank-you note sent!', [
            'gift_order' => GiftOrderResource::one($giftOrder->fresh(['gifter', 'recipient', 'purchases.event', 'purchases.tickets.event']), $user),
        ]);
    }

    /**
     * GET /api/v1/events/{event}/wishlist-friends
     * Friends/followed users who currently have this event on their active wish list.
     */
    public function friendsForEvent(Request $request, Event $event): JsonResponse
    {
        $viewer = $request->user();
        $followingIds = $viewer->following()->pluck('following_id')->all();
        if (empty($followingIds)) {
            return $this->ok('Friends wishing for this event retrieved.', ['items' => []]);
        }

        $friendIds = $viewer->friendIds();
        $blockedIds = array_unique(array_merge(
            $viewer->blockedUsers()->pluck('users.id')->all(),
            $viewer->blockedByUsers()->pluck('users.id')->all()
        ));

        $items = EventWishlistItem::where('event_id', $event->id)
            ->where('status', EventWishlistItem::STATUS_ACTIVE)
            ->whereIn('user_id', $followingIds)
            ->when(! empty($blockedIds), fn ($q) => $q->whereNotIn('user_id', $blockedIds))
            ->where(function ($q) use ($friendIds) {
                $q->whereIn('visibility', [
                    EventWishlistItem::VISIBILITY_PUBLIC,
                    EventWishlistItem::VISIBILITY_FOLLOWERS,
                ]);
                if (! empty($friendIds)) {
                    $q->orWhere(function ($q2) use ($friendIds) {
                        $q2->where('visibility', EventWishlistItem::VISIBILITY_FRIENDS)
                            ->whereIn('user_id', $friendIds);
                    });
                }
            })
            ->with(['user', 'event.organizer', 'event.media', 'pool.contributions'])
            ->latest()
            ->limit(20)
            ->get();

        return $this->ok('Friends wishing for this event retrieved.', [
            'items' => WishlistItemResource::many($items, $viewer),
        ]);
    }

    private function unprocessable(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [],
        ], 422);
    }
}
