<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\UserResource;
use App\Models\Event;
use App\Models\EventCrowdPrompt;
use App\Models\EventWishlistItem;
use App\Models\Notification;
use App\Models\TicketCheckIn;
use App\Models\User;
use App\Models\VibeFlashDrop;
use App\Models\VibeFlashDropClaim;
use App\Models\VibePoll;
use App\Models\VibePollOption;
use App\Models\VibePollVote;
use App\Models\WishlistGiftPool;
use App\Services\EngagementEcosystemService;
use App\Services\VibeHeatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class EngagementController extends ApiController
{
    public function __construct(
        private readonly EngagementEcosystemService $ecosystem,
        private readonly VibeHeatService $vibeHeat
    ) {
    }

    /** GET /api/v1/home/live-pulse */
    public function homeLivePulse(Request $request): JsonResponse
    {
        return $this->ok('Live pulse feed retrieved.', $this->ecosystem->homeLivePulse($request->user()));
    }

    /** GET /api/v1/users/{user}/passport */
    public function userPassport(User $user): JsonResponse
    {
        return $this->ok('Verified Event Passport retrieved.', $this->ecosystem->passportForUser($user));
    }

    /** GET /api/v1/tastemakers/weekly */
    public function weeklyTastemakers(Request $request): JsonResponse
    {
        $city = $request->query('city');

        return $this->ok('Weekly Tastemakers retrieved.', [
            'city' => $city ?: 'Worldwide',
            'tastemakers' => $this->ecosystem->weeklyTastemakers(is_string($city) ? $city : null),
        ]);
    }

    /** GET /api/v1/events/{event}/aftermovie */
    public function eventAftermovie(Request $request, Event $event): JsonResponse
    {
        return $this->ok('Event Aftermovie recap generated.', $this->ecosystem->eventAftermovie($event, $request->user()));
    }

    /** GET /api/v1/vibe-polls */
    public function listPolls(Request $request): JsonResponse
    {
        $viewer = $request->user();
        $polls = VibePoll::with(['user', 'options.event.media'])
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('id')
            ->limit(20)
            ->get();

        $myVotes = $viewer
            ? VibePollVote::where('user_id', $viewer->id)
                ->whereIn('poll_id', $polls->pluck('id')->all())
                ->pluck('option_id', 'poll_id')
            : collect();

        return $this->ok('Active Vibe Polls retrieved.', [
            'polls' => $polls->map(fn (VibePoll $p) => $this->serializePoll($p, $myVotes->get($p->id)))->values(),
        ]);
    }

    /** POST /api/v1/vibe-polls */
    public function createPoll(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'question' => 'required|string|min:4|max:180',
            'poll_type' => 'nullable|in:weekend_move,vibe_check',
            'city' => 'nullable|string|max:80',
            'options' => 'required|array|min:2|max:4',
            'options.*.label' => 'required|string|min:1|max:140',
            'options.*.event_id' => 'nullable|integer|exists:events,id',
        ]);

        $poll = DB::transaction(function () use ($request, $validated) {
            $p = VibePoll::create([
                'user_id' => $request->user()->id,
                'question' => trim($validated['question']),
                'poll_type' => $validated['poll_type'] ?? 'weekend_move',
                'city' => $validated['city'] ?? null,
                'status' => 'active',
                'expires_at' => now()->addHours(24),
            ]);

            foreach ($validated['options'] as $opt) {
                VibePollOption::create([
                    'poll_id' => $p->id,
                    'event_id' => $opt['event_id'] ?? null,
                    'label' => trim($opt['label']),
                    'votes_count' => 0,
                ]);
            }

            return $p->load(['user', 'options.event.media']);
        });

        return $this->ok('Vibe Poll published!', [
            'poll' => $this->serializePoll($poll, null),
        ], 201);
    }

    /** POST /api/v1/vibe-polls/{poll}/vote */
    public function votePoll(Request $request, VibePoll $poll): JsonResponse
    {
        $validated = $request->validate([
            'option_id' => 'required|integer|exists:vibe_poll_options,id',
        ]);

        $option = VibePollOption::where('id', $validated['option_id'])
            ->where('poll_id', $poll->id)
            ->firstOrFail();

        $userId = (int) $request->user()->id;

        DB::transaction(function () use ($poll, $option, $userId) {
            $existing = VibePollVote::where('poll_id', $poll->id)
                ->where('user_id', $userId)
                ->first();

            if ($existing) {
                if ((int) $existing->option_id === (int) $option->id) {
                    return;
                }
                VibePollOption::whereKey($existing->option_id)->where('votes_count', '>', 0)->decrement('votes_count');
                $existing->update(['option_id' => $option->id]);
            } else {
                VibePollVote::create([
                    'poll_id' => $poll->id,
                    'option_id' => $option->id,
                    'user_id' => $userId,
                ]);
            }

            $option->increment('votes_count');
        });

        $fresh = $poll->fresh(['user', 'options.event.media']);

        if ($fresh->user && (int) $fresh->user_id !== $userId) {
            $voter = $request->user();
            $actorName = $voter->full_name ?: ($voter->username ?: 'Someone');
            Notification::record(
                'vibe_poll_vote',
                $fresh->user,
                'New poll vote',
                $actorName.' voted "'.$option->label.'" on your Move Poll.',
                $fresh,
                $voter,
                [
                    'poll_id' => (int) $fresh->id,
                    'event_id' => $option->event_id ? (int) $option->event_id : null,
                    'caption' => $fresh->question,
                ]
            );
        }

        return $this->ok('Vote recorded!', [
            'poll' => $this->serializePoll($fresh, $option->id),
        ]);
    }

    /** GET /api/v1/wishlist/pools */
    public function listWishlistPools(Request $request): JsonResponse
    {
        $viewer = $request->user();
        $pools = WishlistGiftPool::with([
            'recipient',
            'event.media',
            'wishlistItem.user',
            'contributions' => fn ($q) => $q->where('status', 'completed')->latest('id'),
            'contributions.contributor',
        ])
            ->whereIn('status', [WishlistGiftPool::STATUS_OPEN, WishlistGiftPool::STATUS_FUNDED, WishlistGiftPool::STATUS_CREDITED])
            ->latest('id')
            ->limit(40)
            ->get()
            ->filter(function (WishlistGiftPool $p) use ($viewer) {
                $isOwner = $viewer && (int) $p->recipient_user_id === (int) $viewer->id;
                if ($isOwner) {
                    return true;
                }
                if (! $p->wishlistItem || ! \App\Services\WishlistService::canViewItem($p->wishlistItem, $viewer)) {
                    return false;
                }

                return $p->event && $p->event->isUpcoming();
            })
            ->take(25)
            ->values();

        return $this->ok('Wishlist Chip-In Pools retrieved.', [
            'pools' => $pools->map(fn (WishlistGiftPool $p) => $this->serializePool($p))->values(),
        ]);
    }

    /** POST /api/v1/wishlist/{item}/pool */
    public function createWishlistPool(Request $request, EventWishlistItem $item): JsonResponse
    {
        $this->abortUnless((int) $item->user_id === (int) $request->user()->id, 'Only the wishlist owner can open a chip-in pool.');

        if ($item->isFulfilled()) {
            return $this->fail('This wish list item is already fulfilled.', [], 422);
        }

        $validated = $request->validate([
            'ticket_tier' => 'nullable|in:regular,vip,vvip',
            'occasion_label' => 'nullable|string|max:80',
            'occasion_type' => 'nullable|string|max:32',
            'celebration_date' => 'nullable|date',
        ]);

        $event = $item->event()->firstOrFail();
        if (! $event->isUpcoming()) {
            return $this->fail('Chip-in pools can only be opened for upcoming events.', [], 422);
        }

        $tier = $validated['ticket_tier'] ?? ($item->preferred_ticket_type ?: 'regular');
        if (! $event->isTierConfigured($tier)) {
            $tier = 'regular';
        }
        $qty = max(1, (int) $item->remainingQuantity());
        $pricing = \App\Services\EventCheckoutPricing::computeForSelections($event, [$tier => $qty], null);
        $targetAmount = (float) ($pricing['total_base'] ?? 0);

        if ($targetAmount <= 0) {
            return $this->fail('Free events do not require a chip-in pool.', [], 422);
        }

        $pool = WishlistGiftPool::firstOrCreate(
            ['wishlist_item_id' => $item->id],
            [
                'recipient_user_id' => $item->user_id,
                'event_id' => $event->id,
                'ticket_tier' => $tier,
                'desired_quantity' => $qty,
                'target_amount' => $targetAmount,
                'raised_amount' => 0,
                'currency' => config('app.currency', 'UGX'),
                'occasion_label' => $validated['occasion_label'] ?? 'Dream Event',
                'occasion_type' => $validated['occasion_type'] ?? $item->occasion_type,
                'celebration_date' => $validated['celebration_date'] ?? $item->celebration_date,
                'expires_at' => $event->event_date ? \Carbon\Carbon::parse($event->event_date)->endOfDay() : null,
                'status' => WishlistGiftPool::STATUS_OPEN,
            ]
        );

        return $this->ok('Wishlist chip-in pool is live!', [
            'pool' => $this->serializePool($pool->load(['recipient', 'event.media', 'contributions' => fn ($q) => $q->where('status', 'completed')->latest('id'), 'contributions.contributor'])),
        ], 201);
    }

    /** POST /api/v1/wishlist/pools/{pool}/contribute */
    public function contributeWishlistPool(Request $request, WishlistGiftPool $pool): JsonResponse
    {
        $validated = $request->validate([
            'amount' => 'nullable|numeric|min:0',
            'tokens_used' => 'nullable|integer|min:0',
            'message' => 'nullable|string|max:300',
            'is_anonymous' => 'nullable|boolean',
        ]);

        try {
            $result = $this->ecosystem->contributeToWishlistPool(
                $pool,
                $request->user(),
                (float) ($validated['amount'] ?? 0),
                (int) ($validated['tokens_used'] ?? 0),
                $validated['message'] ?? null,
                (bool) ($validated['is_anonymous'] ?? false)
            );
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), [], 422);
        }

        $msg = $result['payment_link']
            ? 'Chip-in payment initialized.'
            : ($result['just_funded'] ? 'Ticket fully funded & sent as a Gift Reveal!' : 'Chip-in added! You earned bonus tokens!');

        return $this->ok($msg, [
            'pool' => $this->serializePool($result['pool']),
            'contribution_id' => $result['contribution']->id ?? null,
            'payment_link' => $result['payment_link'] ?? null,
            'gifter_bonus_tokens' => $result['gifter_bonus_tokens'],
            'just_funded' => $result['just_funded'],
            'conversation_id' => $result['conversation_id'],
        ], 201);
    }

    /** POST /api/v1/wishlist/pools/contributions/{contribution}/verify */
    public function verifyPoolContribution(Request $request, \App\Models\WishlistPoolContribution $contribution): JsonResponse
    {
        $this->abortUnless(
            (int) $contribution->contributor_user_id === (int) $request->user()->id,
            'You can only verify your own chip-in contribution.'
        );

        $validated = $request->validate([
            'transaction_id' => 'required|string|max:64',
        ]);

        $result = $this->ecosystem->verifyAndCompletePoolContribution($contribution, $validated['transaction_id']);

        return $this->ok($result['message'], [
            'status' => $result['status'],
            'provider_verified' => $result['verified'],
            'pool' => $this->serializePool($result['pool']),
            'gifter_bonus_tokens' => $result['gifter_bonus_tokens'],
            'just_funded' => $result['just_funded'],
            'conversation_id' => $result['conversation_id'],
        ]);
    }

    /** GET /api/v1/wishlist/pools/{pool} */
    public function showWishlistPool(Request $request, WishlistGiftPool $pool): JsonResponse
    {
        $viewer = $request->user();
        $isOwner = $viewer && (int) $pool->recipient_user_id === (int) $viewer->id;
        if (! $isOwner && (! $pool->wishlistItem || ! \App\Services\WishlistService::canViewItem($pool->wishlistItem, $viewer))) {
            return $this->fail('You do not have permission to view this chip-in pool.', [], 403);
        }

        $pool->load([
            'recipient',
            'event.media',
            'contributions' => fn ($q) => $q->where('status', 'completed')->latest('id'),
            'contributions.contributor',
        ]);

        return $this->ok('Wishlist pool retrieved.', [
            'pool' => $this->serializePool($pool),
        ]);
    }

    /** POST /api/v1/wishlist/pools/{pool}/credit-wallet */
    public function creditPoolToWallet(Request $request, WishlistGiftPool $pool): JsonResponse
    {
        $this->abortUnless((int) $pool->recipient_user_id === (int) $request->user()->id, 'Only the pool owner can claim wallet credit.');

        if ($pool->status !== WishlistGiftPool::STATUS_OPEN) {
            return $this->fail('Only open pools can be converted to wallet credit.', [], 422);
        }

        $credited = $this->ecosystem->creditExpiredPoolToWallet($pool);

        return $this->ok('Raised funds credited to your reward wallet!', [
            'pool' => $this->serializePool($credited),
        ]);
    }

    /** POST /api/v1/events/{event}/flash-drops */
    public function createFlashDrop(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $organizer = $event->organizer()->first();
        $canManage = $user->is_admin
            || ($organizer && (int) $organizer->user_id === (int) $user->id)
            || ($organizer && $organizer->hasRole($user, ['owner', 'admin', 'manager']));

        $this->abortUnless($canManage, 'Only the event organizer can launch a Vibe Map Flash Drop.');

        $validated = $request->validate([
            'title' => 'required|string|min:3|max:140',
            'perk_type' => 'nullable|in:discount_percent,free_drink,vip_upgrade,express_entry',
            'discount_percent' => 'nullable|integer|min:0|max:80',
            'max_claims' => 'nullable|integer|min:1|max:500',
            'radius_km' => 'nullable|numeric|min:1|max:100',
            'duration_minutes' => 'nullable|integer|min:15|max:240',
        ]);

        $drop = VibeFlashDrop::create([
            'event_id' => $event->id,
            'organizer_id' => $organizer->id,
            'title' => trim($validated['title']),
            'perk_type' => $validated['perk_type'] ?? 'discount_percent',
            'discount_percent' => (int) ($validated['discount_percent'] ?? 25),
            'max_claims' => (int) ($validated['max_claims'] ?? 25),
            'claims_count' => 0,
            'radius_km' => (float) ($validated['radius_km'] ?? 15.0),
            'status' => VibeFlashDrop::STATUS_ACTIVE,
            'starts_at' => now(),
            'expires_at' => now()->addMinutes((int) ($validated['duration_minutes'] ?? 60)),
        ]);

        return $this->ok('Flash Boost Drop is live on the Vibe Map!', [
            'flash_drop' => $this->serializeFlashDrop($drop),
        ], 201);
    }

    /** POST /api/v1/map/flash-drops/{drop}/claim */
    public function claimFlashDrop(Request $request, VibeFlashDrop $drop): JsonResponse
    {
        $validated = $request->validate([
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
        ]);

        if ($drop->status !== VibeFlashDrop::STATUS_ACTIVE || ($drop->expires_at && $drop->expires_at->isPast())) {
            return $this->fail('This Flash Drop has expired.', [], 422);
        }

        // Optional proximity guard if coordinates are provided
        if (isset($validated['lat'], $validated['lng']) && $drop->event && $drop->event->latitude !== null && $drop->event->longitude !== null) {
            $dist = $this->vibeHeat->haversineKm(
                (float) $validated['lat'],
                (float) $validated['lng'],
                (float) $drop->event->latitude,
                (float) $drop->event->longitude
            );
            if ($dist > (float) $drop->radius_km) {
                return $this->fail('Move within '.(int) $drop->radius_km.' km of the venue to claim this Flash Drop.', [], 422);
            }
        }

        $userId = (int) $request->user()->id;

        try {
            $claim = DB::transaction(function () use ($drop, $userId) {
                $locked = VibeFlashDrop::whereKey($drop->id)->lockForUpdate()->firstOrFail();

                $existing = VibeFlashDropClaim::where('drop_id', $locked->id)
                    ->where('user_id', $userId)
                    ->first();
                if ($existing) {
                    return $existing;
                }

                if ($locked->claims_count >= $locked->max_claims) {
                    $locked->update(['status' => VibeFlashDrop::STATUS_EXHAUSTED]);
                    throw new RuntimeException('All spots for this Flash Drop have been claimed!');
                }

                $created = VibeFlashDropClaim::create([
                    'drop_id' => $locked->id,
                    'user_id' => $userId,
                    'claim_code' => 'FLS-'.strtoupper(Str::random(7)),
                    'claimed_at' => now(),
                ]);

                $locked->increment('claims_count');
                if ($locked->claims_count + 1 >= $locked->max_claims) {
                    $locked->update(['status' => VibeFlashDrop::STATUS_EXHAUSTED]);
                }

                return $created;
            });
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), [], 422);
        }

        return $this->ok('Flash Drop claimed! Show this code at entry or checkout.', [
            'claim' => [
                'id' => (int) $claim->id,
                'claim_code' => $claim->claim_code,
                'claimed_at' => optional($claim->claimed_at)->toIso8601String(),
            ],
            'flash_drop' => $this->serializeFlashDrop($drop->fresh()),
        ], 201);
    }

    /** GET /api/v1/events/{event}/crowd-pulse */
    public function listCrowdPrompts(Event $event): JsonResponse
    {
        $prompts = EventCrowdPrompt::with('user')
            ->where('event_id', $event->id)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('id')
            ->limit(30)
            ->get();

        $totalFire = (int) $prompts->sum('fire_count');
        $totalIce = (int) $prompts->sum('ice_count');
        $heatPercent = ($totalFire + $totalIce) > 0
            ? (int) round(($totalFire / ($totalFire + $totalIce)) * 100)
            : 100;

        return $this->ok('In-The-Crowd live icebreakers retrieved.', [
            'crowd_heat_percent' => $heatPercent,
            'prompts' => $prompts->map(fn (EventCrowdPrompt $p) => $this->serializePrompt($p))->values(),
        ]);
    }

    /** POST /api/v1/events/{event}/crowd-prompts */
    public function createCrowdPrompt(Request $request, Event $event): JsonResponse
    {
        $validated = $request->validate([
            'prompt_type' => 'nullable|in:stage_check,table_split,dj_rating,shoutout',
            'body' => 'required|string|min:2|max:240',
            'zone_label' => 'nullable|string|max:60',
        ]);

        $user = $request->user();
        $isVerified = TicketCheckIn::where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->exists();

        $prompt = EventCrowdPrompt::create([
            'event_id' => $event->id,
            'user_id' => $user->id,
            'prompt_type' => $validated['prompt_type'] ?? 'shoutout',
            'body' => trim($validated['body']),
            'zone_label' => ! empty($validated['zone_label']) ? trim((string) $validated['zone_label']) : null,
            'is_verified_attendee' => $isVerified,
            'expires_at' => now()->addHours(12),
        ])->load('user');

        return $this->ok('Crowd icebreaker posted!', [
            'prompt' => $this->serializePrompt($prompt),
        ], 201);
    }

    /** POST /api/v1/crowd-prompts/{prompt}/react */
    public function reactCrowdPrompt(Request $request, EventCrowdPrompt $prompt): JsonResponse
    {
        $validated = $request->validate([
            'reaction' => 'required|in:fire,ice',
        ]);

        if ($validated['reaction'] === 'fire') {
            $prompt->increment('fire_count');
        } else {
            $prompt->increment('ice_count');
        }

        $actor = $request->user();
        if ($prompt->user && (int) $prompt->user_id !== (int) $actor->id) {
            $actorName = $actor->full_name ?: ($actor->username ?: 'Someone');
            Notification::record(
                'crowd_prompt_reaction',
                $prompt->user,
                'Crowd pulse reaction',
                $actorName.' reacted to your crowd prompt.',
                $prompt->event ?: $prompt,
                $actor,
                [
                    'event_id' => (int) $prompt->event_id,
                    'comment' => $prompt->body,
                ]
            );
        }

        return $this->ok('Crowd reaction recorded.', [
            'prompt' => $this->serializePrompt($prompt->fresh('user')),
        ]);
    }

    /** GET /api/v1/matches/vibe-twins */
    public function vibeTwins(Request $request): JsonResponse
    {
        return $this->ok('Vibe Twins retrieved.', [
            'twins' => $this->ecosystem->vibeTwinsForUser($request->user()),
        ]);
    }

    private function serializePoll(VibePoll $poll, ?int $viewerOptionId): array
    {
        $totalVotes = max(0, (int) $poll->options->sum('votes_count'));

        return [
            'id' => (int) $poll->id,
            'question' => $poll->question,
            'poll_type' => $poll->poll_type,
            'city' => $poll->city,
            'status' => $poll->status,
            'total_votes' => $totalVotes,
            'viewer_voted_option_id' => $viewerOptionId ? (int) $viewerOptionId : null,
            'expires_at' => optional($poll->expires_at)->toIso8601String(),
            'created_at' => optional($poll->created_at)->toIso8601String(),
            'user' => UserResource::public($poll->user),
            'options' => $poll->options->map(fn (VibePollOption $o) => [
                'id' => (int) $o->id,
                'event_id' => $o->event_id ? (int) $o->event_id : null,
                'label' => $o->label,
                'votes_count' => (int) $o->votes_count,
                'percent' => $totalVotes > 0 ? (int) round(($o->votes_count / $totalVotes) * 100) : 0,
                'event_image' => $o->event?->first_media_url,
            ])->values()->all(),
        ];
    }

    private function serializePool(WishlistGiftPool $pool): array
    {
        $pct = $pool->target_amount > 0
            ? min(100, (int) round(($pool->raised_amount / $pool->target_amount) * 100))
            : 0;

        $completed = $pool->contributions->where('status', 'completed');

        return [
            'id' => (int) $pool->id,
            'uuid' => $pool->uuid,
            'share_url' => $pool->uuid ? url('/w/'.$pool->uuid) : null,
            'wishlist_item_id' => (int) $pool->wishlist_item_id,
            'event_id' => (int) $pool->event_id,
            'event_name' => $pool->event?->event_name ?? 'Event',
            'event_image' => $pool->event?->first_media_url,
            'ticket_tier' => $pool->ticket_tier,
            'desired_quantity' => max(1, (int) ($pool->desired_quantity ?: 1)),
            'target_amount' => (float) $pool->target_amount,
            'raised_amount' => (float) $pool->raised_amount,
            'remaining_amount' => max(0.0, round((float) $pool->target_amount - (float) $pool->raised_amount, 2)),
            'progress_percent' => $pct,
            'currency' => $pool->currency,
            'occasion_label' => $pool->occasion_label,
            'occasion_type' => $pool->occasion_type,
            'celebration_date' => $pool->celebration_date?->toDateString(),
            'status' => $pool->status,
            'fallback_credit_tokens' => (int) ($pool->fallback_credit_tokens ?? 0),
            'recipient' => UserResource::public($pool->recipient),
            'contributors_count' => $completed->map(
                fn ($c) => $c->contributor_user_id ? 'u:'.$c->contributor_user_id : 'g:'.$c->id
            )->unique()->count(),
            'recent_contributions' => $completed->take(5)->map(fn ($c) => [
                'id' => (int) $c->id,
                'amount' => (float) $c->amount,
                'message' => $c->message,
                'is_anonymous' => (bool) $c->is_anonymous,
                'contributor' => $c->is_anonymous
                    ? null
                    : ($c->contributor
                        ? UserResource::public($c->contributor)
                        : ($c->guest_name ? ['id' => 0, 'full_name' => $c->guest_name, 'username' => 'guest', 'avatar' => null] : null)),
                'created_at' => optional($c->created_at)->toIso8601String(),
            ])->values()->all(),
        ];
    }

    private function serializeFlashDrop(VibeFlashDrop $drop): array
    {
        return [
            'id' => (int) $drop->id,
            'event_id' => (int) $drop->event_id,
            'title' => $drop->title,
            'perk_type' => $drop->perk_type,
            'discount_percent' => (int) $drop->discount_percent,
            'max_claims' => (int) $drop->max_claims,
            'claims_count' => (int) $drop->claims_count,
            'remaining_claims' => max(0, (int) $drop->max_claims - (int) $drop->claims_count),
            'radius_km' => (float) $drop->radius_km,
            'status' => $drop->status,
            'expires_at' => optional($drop->expires_at)->toIso8601String(),
        ];
    }

    private function serializePrompt(EventCrowdPrompt $p): array
    {
        return [
            'id' => (int) $p->id,
            'event_id' => (int) $p->event_id,
            'prompt_type' => $p->prompt_type,
            'body' => $p->body,
            'zone_label' => $p->zone_label,
            'is_verified_attendee' => (bool) $p->is_verified_attendee,
            'fire_count' => (int) $p->fire_count,
            'ice_count' => (int) $p->ice_count,
            'user' => UserResource::public($p->user),
            'created_at' => optional($p->created_at)->toIso8601String(),
        ];
    }
}
