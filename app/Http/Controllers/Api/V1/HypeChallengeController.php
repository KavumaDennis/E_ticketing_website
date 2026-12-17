<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\TrendResource;
use App\Http\Resources\UserResource;
use App\Models\Event;
use App\Models\EventChallengeEntry;
use App\Models\EventHypeChallenge;
use App\Models\EventMediaKitAsset;
use App\Models\Hashtag;
use App\Models\Notification;
use App\Models\TicketPurchase;
use App\Models\Trend;
use App\Models\User;
use App\Services\Marketing\PromoterWalletService;
use App\Services\PaymentFulfillmentService;
use App\Services\RewardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class HypeChallengeController extends ApiController
{
    public function __construct(
        private readonly PromoterWalletService $wallet
    ) {
    }

    /**
     * GET /api/v1/events/{event}/challenges
     */
    public function index(Request $request, Event $event): JsonResponse
    {
        $challenges = EventHypeChallenge::where('event_id', $event->id)
            ->withCount('entries')
            ->latest('id')
            ->get();

        $userId = $request->user()?->id;
        $enteredChallengeIds = $userId
            ? EventChallengeEntry::whereIn('challenge_id', $challenges->pluck('id'))
                ->where('user_id', $userId)
                ->pluck('challenge_id')
                ->all()
            : [];

        return $this->ok('Event hype challenges retrieved.', [
            'challenges' => $challenges->map(fn (EventHypeChallenge $c) => $this->serializeChallenge($c, in_array($c->id, $enteredChallengeIds, true)))->values(),
        ]);
    }

    /**
     * POST /api/v1/events/{event}/challenges
     */
    public function store(Request $request, Event $event): JsonResponse
    {
        $this->assertCanManageEvent($request->user(), $event);

        $validated = $request->validate([
            'title' => 'required|string|max:140',
            'description' => 'nullable|string|max:2000',
            'hashtag' => 'nullable|string|max:64',
            'prize_summary' => 'required|string|max:180',
            'reward_tokens' => 'nullable|integer|min:0|max:50000',
            'reward_cash_ugx' => 'nullable|numeric|min:0|max:5000000',
            'free_ticket_tier' => 'nullable|in:regular,vip,vvip',
            'starts_at' => 'nullable|date',
            'ends_at' => 'nullable|date|after_or_equal:starts_at',
            'status' => 'nullable|in:draft,active,ended',
        ]);

        $hashtag = isset($validated['hashtag']) ? Hashtag::normalize((string) $validated['hashtag']) : null;
        if ($hashtag) {
            Hashtag::firstOrCreate(['tag' => $hashtag]);
        }

        $challenge = EventHypeChallenge::create([
            'event_id' => $event->id,
            'created_by_user_id' => $request->user()->id,
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'hashtag' => $hashtag ?: null,
            'prize_summary' => $validated['prize_summary'],
            'reward_tokens' => (int) ($validated['reward_tokens'] ?? 2000),
            'reward_cash_ugx' => (float) ($validated['reward_cash_ugx'] ?? 0),
            'free_ticket_tier' => $validated['free_ticket_tier'] ?? null,
            'starts_at' => $validated['starts_at'] ?? now(),
            'ends_at' => $validated['ends_at'] ?? $event->startsAt(),
            'status' => $validated['status'] ?? EventHypeChallenge::STATUS_ACTIVE,
        ]);

        return $this->ok('Hype Challenge created.', [
            'challenge' => $this->serializeChallenge($challenge->loadCount('entries'), false),
        ], 201);
    }

    /**
     * PUT /api/v1/challenges/{challenge}
     */
    public function update(Request $request, EventHypeChallenge $challenge): JsonResponse
    {
        $this->assertCanManageEvent($request->user(), $challenge->event);

        $validated = $request->validate([
            'title' => 'sometimes|string|max:140',
            'description' => 'sometimes|nullable|string|max:2000',
            'hashtag' => 'sometimes|nullable|string|max:64',
            'prize_summary' => 'sometimes|string|max:180',
            'reward_tokens' => 'sometimes|integer|min:0|max:50000',
            'reward_cash_ugx' => 'sometimes|numeric|min:0|max:5000000',
            'free_ticket_tier' => 'sometimes|nullable|in:regular,vip,vvip',
            'status' => 'sometimes|in:draft,active,ended',
        ]);

        if (array_key_exists('hashtag', $validated) && $validated['hashtag'] !== null) {
            $validated['hashtag'] = Hashtag::normalize((string) $validated['hashtag']);
            if ($validated['hashtag']) {
                Hashtag::firstOrCreate(['tag' => $validated['hashtag']]);
            }
        }

        $challenge->update($validated);

        return $this->ok('Hype Challenge updated.', [
            'challenge' => $this->serializeChallenge($challenge->fresh()->loadCount('entries'), false),
        ]);
    }

    /**
     * DELETE /api/v1/challenges/{challenge}
     */
    public function destroy(Request $request, EventHypeChallenge $challenge): JsonResponse
    {
        $this->assertCanManageEvent($request->user(), $challenge->event);
        $challenge->delete();

        return $this->ok('Hype Challenge deleted.');
    }

    /**
     * GET /api/v1/challenges/{challenge}/entries
     */
    public function entries(Request $request, EventHypeChallenge $challenge): JsonResponse
    {
        $entries = EventChallengeEntry::where('challenge_id', $challenge->id)
            ->with(['user', 'trend.user', 'trend.media'])
            ->orderByDesc('is_winner')
            ->latest('id')
            ->get();

        $viewer = $request->user();

        return $this->ok('Challenge entries retrieved.', [
            'challenge' => $this->serializeChallenge($challenge->loadCount('entries'), false),
            'entries' => $entries->map(fn (EventChallengeEntry $e) => [
                'id' => (int) $e->id,
                'challenge_id' => (int) $e->challenge_id,
                'user' => UserResource::public($e->user),
                'trend' => $e->trend ? TrendResource::one($e->trend, $viewer) : null,
                'is_winner' => (bool) $e->is_winner,
                'winner_rank' => $e->winner_rank,
                'rewarded_at' => optional($e->rewarded_at)->toIso8601String(),
                'created_at' => optional($e->created_at)->toIso8601String(),
            ])->values(),
        ]);
    }

    /**
     * POST /api/v1/challenges/{challenge}/enter
     */
    public function enter(Request $request, EventHypeChallenge $challenge): JsonResponse
    {
        if ($challenge->status !== EventHypeChallenge::STATUS_ACTIVE) {
            return $this->fail('This challenge is not currently accepting entries.', [], 422);
        }

        $validated = $request->validate([
            'trend_id' => 'required|integer|exists:trends,id',
        ]);

        $trend = Trend::findOrFail($validated['trend_id']);
        $this->abortUnless((int) $trend->user_id === (int) $request->user()->id, 'You can only enter your own Trend.');

        if (! $trend->event_id) {
            $trend->update(['event_id' => $challenge->event_id]);
        }

        $entry = EventChallengeEntry::firstOrCreate(
            [
                'challenge_id' => $challenge->id,
                'trend_id' => $trend->id,
            ],
            [
                'user_id' => $request->user()->id,
            ]
        );

        return $this->ok('Entered Hype Challenge!', [
            'entry' => [
                'id' => (int) $entry->id,
                'challenge_id' => (int) $entry->challenge_id,
                'trend_id' => (int) $entry->trend_id,
                'created_at' => optional($entry->created_at)->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * POST /api/v1/challenges/{challenge}/winners
     */
    public function awardWinner(Request $request, EventHypeChallenge $challenge): JsonResponse
    {
        $event = $challenge->event;
        $this->assertCanManageEvent($request->user(), $event);

        $validated = $request->validate([
            'entry_id' => 'required|integer|exists:event_challenge_entries,id',
            'rank' => 'nullable|integer|min:1|max:10',
        ]);

        $entry = EventChallengeEntry::where('id', $validated['entry_id'])
            ->where('challenge_id', $challenge->id)
            ->with('user')
            ->firstOrFail();

        if ($entry->is_winner && $entry->rewarded_at !== null) {
            return $this->ok('Winner was already rewarded.', ['entry_id' => (int) $entry->id]);
        }

        $winner = $entry->user;
        $entry->update([
            'is_winner' => true,
            'winner_rank' => (int) ($validated['rank'] ?? 1),
            'rewarded_at' => now(),
        ]);

        if ($winner) {
            if ($challenge->reward_tokens > 0) {
                RewardService::earn(
                    $winner,
                    (int) $challenge->reward_tokens,
                    "Won Hype Challenge: {$challenge->title}",
                    EventHypeChallenge::class,
                    (int) $challenge->id,
                    'challenge_win_tok:'.$challenge->id.':'.$entry->id
                );
                RewardService::recordReputation($winner, 'hype_challenge_winner', 50, EventHypeChallenge::class, (int) $challenge->id);
            }

            if ((float) $challenge->reward_cash_ugx > 0) {
                $this->wallet->creditDirectCashPrize(
                    $winner,
                    (float) $challenge->reward_cash_ugx,
                    "Hype Challenge cash prize: {$challenge->title}",
                    EventHypeChallenge::class,
                    (int) $challenge->id,
                    'challenge_win_cash:'.$challenge->id.':'.$entry->id
                );
            }

            if ($challenge->free_ticket_tier) {
                $tier = $challenge->free_ticket_tier;
                $purchase = TicketPurchase::create([
                    'user_id' => $winner->id,
                    'event_id' => $event->id,
                    'ticket_type' => $tier,
                    'quantity' => 1,
                    'base_total' => 0,
                    'service_fee' => 0,
                    'total' => 0,
                    'total_base' => 0,
                    'currency' => config('app.currency', 'UGX'),
                    'base_currency' => config('app.currency', 'UGX'),
                    'payment_method' => 'challenge_prize',
                    'external_id' => 'chlg-'.$challenge->id.'-'.$winner->id.'-'.Str::random(6),
                    'status' => 'pending',
                    'ticket_breakdown' => [$tier => ['quantity' => 1, 'unit_price' => 0]],
                ]);
                app(PaymentFulfillmentService::class)->completeFreePurchase($purchase);
            }

            Notification::record(
                'challenge_winner',
                $winner,
                'You Won the Hype Challenge!',
                "Congrats! Your entry won \"{$challenge->title}\" for {$event->event_name}. Prize: {$challenge->prize_summary}",
                $event,
                $request->user(),
                $event->activityPreview() + ['challenge_id' => (int) $challenge->id],
                'success'
            );
        }

        return $this->ok('Challenge winner crowned and rewarded!', [
            'entry_id' => (int) $entry->id,
            'is_winner' => true,
            'winner_rank' => (int) $entry->winner_rank,
        ]);
    }

    /**
     * GET /api/v1/events/{event}/media-kit
     */
    public function mediaKitIndex(Event $event): JsonResponse
    {
        $assets = EventMediaKitAsset::where('event_id', $event->id)
            ->latest('id')
            ->get();

        return $this->ok('Official Event Media Kit retrieved.', [
            'assets' => $assets->map(fn (EventMediaKitAsset $a) => $this->serializeAsset($a))->values(),
        ]);
    }

    /**
     * POST /api/v1/events/{event}/media-kit
     */
    public function mediaKitStore(Request $request, Event $event): JsonResponse
    {
        $this->assertCanManageEvent($request->user(), $event);

        $validated = $request->validate([
            'title' => 'required|string|max:120',
            'asset_type' => 'required|in:poster,teaser_video,sticker,audio',
            'file' => 'required|file|mimes:jpg,jpeg,png,webp,mp4,mov,webm,mp3,wav,m4a|max:51200',
        ]);

        $file = $request->file('file');
        $path = $file->store('media-kits/event-'.$event->id, 'public');

        $asset = EventMediaKitAsset::create([
            'event_id' => $event->id,
            'uploaded_by_user_id' => $request->user()->id,
            'title' => $validated['title'],
            'asset_type' => $validated['asset_type'],
            'file_path' => $path,
            'mime_type' => $file->getClientMimeType(),
            'file_size' => (int) $file->getSize(),
        ]);

        return $this->ok('Media kit asset uploaded.', [
            'asset' => $this->serializeAsset($asset),
        ], 201);
    }

    /**
     * DELETE /api/v1/media-kit/{asset}
     */
    public function mediaKitDestroy(Request $request, EventMediaKitAsset $asset): JsonResponse
    {
        $this->assertCanManageEvent($request->user(), $asset->event);

        if ($asset->file_path) {
            Storage::disk('public')->delete($asset->file_path);
        }
        $asset->delete();

        return $this->ok('Media kit asset removed.');
    }

    /**
     * POST /api/v1/media-kit/{asset}/download
     */
    public function mediaKitDownload(EventMediaKitAsset $asset): JsonResponse
    {
        $asset->increment('downloads_count');

        return $this->ok('Media kit asset ready.', [
            'asset' => $this->serializeAsset($asset->fresh()),
        ]);
    }

    private function assertCanManageEvent(User $user, Event $event): void
    {
        if ($user->is_admin) {
            return;
        }
        $organizer = $event->relationLoaded('organizer') ? $event->organizer : $event->organizer()->first();
        $isOwner = $organizer && (int) $organizer->user_id === (int) $user->id;
        $isMember = $organizer && $organizer->hasRole($user, ['owner', 'editor']);
        $this->abortUnless($isOwner || $isMember, 'Only the event organizer can manage challenges and media kits.');
    }

    private function serializeChallenge(EventHypeChallenge $c, bool $hasEntered): array
    {
        return [
            'id' => (int) $c->id,
            'event_id' => (int) $c->event_id,
            'title' => $c->title,
            'description' => $c->description,
            'hashtag' => $c->hashtag,
            'prize_summary' => $c->prize_summary,
            'reward_tokens' => (int) $c->reward_tokens,
            'reward_cash_ugx' => (float) $c->reward_cash_ugx,
            'free_ticket_tier' => $c->free_ticket_tier,
            'starts_at' => optional($c->starts_at)->toIso8601String(),
            'ends_at' => optional($c->ends_at)->toIso8601String(),
            'status' => $c->status,
            'entries_count' => (int) ($c->entries_count ?? $c->entries()->count()),
            'has_entered' => $hasEntered,
            'created_at' => optional($c->created_at)->toIso8601String(),
        ];
    }

    private function serializeAsset(EventMediaKitAsset $a): array
    {
        return [
            'id' => (int) $a->id,
            'event_id' => (int) $a->event_id,
            'title' => $a->title,
            'asset_type' => $a->asset_type,
            'url' => $a->url,
            'mime_type' => $a->mime_type,
            'file_size' => (int) $a->file_size,
            'downloads_count' => (int) $a->downloads_count,
            'created_at' => optional($a->created_at)->toIso8601String(),
        ];
    }
}
