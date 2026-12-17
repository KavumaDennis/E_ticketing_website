<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\EventResource;
use App\Http\Resources\OrganizerResource;
use App\Http\Resources\UserResource;
use App\Models\Event;
use App\Models\Notification;
use App\Models\Organizer;
use App\Models\OrganizerMember;
use App\Models\PayoutRequest;
use App\Models\PromoCode;
use App\Models\TicketCheckIn;
use App\Models\TicketPurchase;
use App\Models\User;
use App\Services\OrganizerUpgradeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class OrganizerController extends ApiController
{
    public function __construct(private readonly OrganizerUpgradeService $upgradeService)
    {
    }

    /**
     * GET /api/v1/organizers
     */
    public function index(Request $request): JsonResponse
    {
        $query = Organizer::withCount('events', 'followers');

        if ($request->filled('search')) {
            $query->where('business_name', 'like', "%{$request->search}%");
        }

        if ($request->boolean('verified')) {
            $query->where('is_verified', true);
        }

        $organizers = $query->orderBy('business_name')->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($organizers, 'Organizers retrieved successfully.', [
            'organizers' => OrganizerResource::many($organizers->items()),
        ]);
    }

    /**
     * GET /api/v1/organizers/{organizer}
     */
    public function show(Request $request, Organizer $organizer): JsonResponse
    {
        $organizer->loadCount(['events', 'followers']);
        $organizer->load(['user', 'events.media']);

        return $this->ok('Organizer retrieved successfully.', [
            'organizer' => OrganizerResource::one($organizer, includeContact: true, includePrivate: false),
            'events' => EventResource::many($organizer->events, $request->user()),
        ]);
    }

    /**
     * GET /api/v1/organizer — the signed-in user's organizer studio payload,
     * including personal hosted events (before upgrade), upgrade progress,
     * live metrics, payout requests, promo codes, and team members.
     */
    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();
        $organizer = Organizer::forManagingUser($user);
        $status = $this->upgradeService->statusFor($user);

        if (! $organizer) {
            $personalEvents = Schema::hasColumn('events', 'created_by_user_id')
                ? Event::where('created_by_user_id', $user->id)
                    ->with(['organizer', 'media'])
                    ->withCount(['likes', 'comments', 'shares', 'savedBy as saves_count'])
                    ->latest()
                    ->get()
                : collect();

            $personalEventIds = $personalEvents->pluck('id');
            $personalTickets = $personalEventIds->isEmpty()
                ? 0
                : (int) TicketPurchase::whereIn('event_id', $personalEventIds)
                    ->where('status', 'paid')
                    ->where('quantity', '>', 0)
                    ->sum('quantity');
            $personalRevenue = $personalEventIds->isEmpty()
                ? 0.0
                : (float) TicketPurchase::whereIn('event_id', $personalEventIds)
                    ->where('status', 'paid')
                    ->sum('base_total');

            $personalMetrics = $this->buildEventMetrics($personalEventIds->all());

            return $this->ok('Organizer studio status retrieved.', [
                'organizer' => null,
                'my_role' => 'owner',
                'status' => $status,
                'events' => EventResource::many($personalEvents, $user),
                'event_metrics' => $personalMetrics,
                'stats' => [
                    'events_count' => $personalEvents->count(),
                    'tickets_sold' => $personalTickets,
                    'total_revenue' => $personalRevenue,
                    'available_balance' => 0,
                    'paid_out' => 0,
                    'followers_count' => 0,
                    'currency' => config('app.currency', 'UGX'),
                ],
                'payout_requests' => [],
                'promo_codes' => [],
                'team_members' => [],
            ]);
        }

        $myRole = $this->resolveRole($organizer, $user);
        $canViewFinance = in_array($myRole, ['owner', 'finance'], true);
        $canViewPromos = in_array($myRole, ['owner', 'editor'], true);
        $canViewTeam = $myRole === 'owner';

        $organizer->loadCount(['events', 'followers']);
        $events = $organizer->events()
            ->with(['organizer', 'media'])
            ->withCount(['likes', 'comments', 'shares', 'savedBy as saves_count'])
            ->latest()
            ->get();

        $eventIds = $events->pluck('id');
        $eventMetrics = $this->buildEventMetrics($eventIds->all());
        $ticketsSold = $eventIds->isEmpty()
            ? 0
            : (int) TicketPurchase::whereIn('event_id', $eventIds)
                ->where('status', 'paid')
                ->where('quantity', '>', 0)
                ->sum('quantity');

        $totalRevenue = $canViewFinance ? (float) $organizer->getTotalEarnings() : 0.0;
        $paidOut = $canViewFinance ? (float) $organizer->getPaidOutAmount() : 0.0;
        $availableBalance = $canViewFinance ? (float) $organizer->getAvailableBalance() : 0.0;

        $payouts = $canViewFinance
            ? $organizer->payoutRequests()->latest()->take(25)->get()->map(fn (PayoutRequest $p) => [
                'id' => (int) $p->id,
                'amount' => (float) $p->amount,
                'payment_method' => $p->payment_method,
                'payment_details' => $p->payment_details,
                'status' => $p->status,
                'admin_note' => $p->admin_note,
                'processed_at' => optional($p->processed_at)->toIso8601String(),
                'created_at' => optional($p->created_at)->toIso8601String(),
            ])->values()
            : collect();

        $promos = $canViewPromos
            ? $organizer->promoCodes()->with('event:id,event_name')->latest()->take(40)->get()->map(fn (PromoCode $c) => [
                'id' => (int) $c->id,
                'code' => $c->code,
                'discount_type' => $c->discount_type,
                'discount_amount' => (float) $c->discount_amount,
                'event_id' => $c->event_id ? (int) $c->event_id : null,
                'event_name' => $c->event?->event_name,
                'usage_limit' => $c->usage_limit ? (int) $c->usage_limit : null,
                'used_count' => (int) ($c->used_count ?? 0),
                'expires_at' => optional($c->expires_at)->toIso8601String(),
                'status' => (bool) $c->status,
            ])->values()
            : collect();

        $team = $canViewTeam
            ? $organizer->members()->with('user')->get()->map(fn (OrganizerMember $m) => [
                'id' => (int) $m->id,
                'role' => $m->role,
                'user' => UserResource::public($m->user),
                'email' => $m->user?->email,
            ])->values()
            : collect();

        return $this->ok('Organizer profile retrieved successfully.', [
            'organizer' => OrganizerResource::one($organizer, includeContact: true, includePrivate: $canViewFinance),
            'my_role' => $myRole,
            'status' => $status,
            'events' => EventResource::many($events, $user),
            'event_metrics' => $eventMetrics,
            'stats' => [
                'events_count' => (int) $organizer->events_count,
                'tickets_sold' => $ticketsSold,
                'total_revenue' => $totalRevenue,
                'available_balance' => $availableBalance,
                'paid_out' => $paidOut,
                'followers_count' => (int) $organizer->followers_count,
                'currency' => config('app.currency', 'UGX'),
            ],
            'payout_requests' => $payouts,
            'promo_codes' => $promos,
            'team_members' => $team,
        ]);
    }

    /**
     * POST /api/v1/organizer & POST /api/v1/organizer/upgrade
     * Manually switch from normal user -> organizer OR update organizer settings.
     */
    public function upsert(Request $request): JsonResponse
    {
        $user = $request->user();
        $ownedOrganizer = Organizer::where('user_id', $user->id)->first();
        $managedOrganizer = Organizer::forManagingUser($user);

        // Prevent non-owner staff members from accidentally creating a duplicate Organizer when saving Settings.
        if (! $ownedOrganizer && $managedOrganizer) {
            $this->abortUnless(
                $managedOrganizer->hasRole($user, ['owner']),
                'Only organizer owners can update organization settings.'
            );
            $organizer = $managedOrganizer;
        } else {
            $organizer = $ownedOrganizer;
        }

        $uniqueEmail = 'unique:organizers,business_email'.($organizer ? ','.$organizer->id : '');

        $validated = $request->validate([
            'business_name' => 'required|string|max:255',
            'business_email' => 'required|email|max:255|'.$uniqueEmail,
            'business_website' => 'nullable|string|max:255',
            'contact_email' => 'nullable|email|max:255',
            'contact_number' => 'nullable|string|max:32',
            'description' => 'nullable|string|max:2000',
            'payout_frequency' => 'nullable|in:daily,weekly,monthly',
            'payout_mobile_money_number' => 'nullable|string|max:60',
            'payout_bank_name' => 'nullable|string|max:150',
            'payout_account_number' => 'nullable|string|max:100',
            'payout_account_name' => 'nullable|string|max:150',
            'ticket_instructions' => 'nullable|string|max:2000',
            'show_logo_in_ticket' => 'nullable|boolean',
            'facebook_url' => 'nullable|string|max:255',
            'instagram_url' => 'nullable|string|max:255',
            'twitter_url' => 'nullable|string|max:255',
            'linkedin_url' => 'nullable|string|max:255',
            'organizer_image' => 'nullable|image|max:4096',
        ]);

        // Only update optional fields that were actually sent in the request,
        // allowing explicit null/empty values to clear a previously saved field.
        $attributes = [
            'business_name' => $validated['business_name'],
            'business_email' => $validated['business_email'],
        ];

        $clearableFields = [
            'business_website',
            'contact_email',
            'contact_number',
            'description',
            'payout_mobile_money_number',
            'payout_bank_name',
            'payout_account_number',
            'payout_account_name',
            'ticket_instructions',
            'facebook_url',
            'instagram_url',
            'twitter_url',
            'linkedin_url',
        ];

        foreach ($clearableFields as $field) {
            if (array_key_exists($field, $validated)) {
                $val = $validated[$field];
                $attributes[$field] = ($val === '' || $val === null) ? null : $val;
            }
        }

        if (array_key_exists('payout_frequency', $validated) && $validated['payout_frequency']) {
            $attributes['payout_frequency'] = $validated['payout_frequency'];
        } elseif (! $organizer) {
            $attributes['payout_frequency'] = 'weekly';
        }

        if ($request->has('show_logo_in_ticket')) {
            $attributes['show_logo_in_ticket'] = $request->boolean('show_logo_in_ticket');
        }

        if ($request->hasFile('organizer_image')) {
            if ($organizer?->organizer_image) {
                Storage::disk('public')->delete($organizer->organizer_image);
            }
            $attributes['organizer_image'] = $request->file('organizer_image')->store('organizers', 'public');
        }

        if ($organizer && (int) $organizer->user_id !== (int) $user->id) {
            $organizer->update($attributes);

            return $this->ok('Organizer settings updated successfully.', [
                'organizer' => OrganizerResource::one($organizer->fresh(), includeContact: true, includePrivate: true),
                'migrated_events' => 0,
                'status' => $this->upgradeService->statusFor($user->fresh()),
            ]);
        }

        $result = $this->upgradeService->upgradeUser($user, $attributes, 'manual');

        return $this->ok(
            $result['created']
                ? 'Welcome to Organizer Mode! Your organizer profile is live.'
                : 'Organizer settings updated successfully.',
            [
                'organizer' => OrganizerResource::one($result['organizer'], includeContact: true, includePrivate: true),
                'migrated_events' => $result['migrated_events'],
                'status' => $this->upgradeService->statusFor($user->fresh()),
            ],
            $result['created'] ? 201 : 200
        );
    }

    /**
     * POST /api/v1/organizer/payouts — Request a payout from available balance atomically.
     */
    public function requestPayout(Request $request): JsonResponse
    {
        $user = $request->user();
        $organizer = Organizer::forManagingUser($user);
        $this->abortUnless(
            $organizer && ((int) $organizer->user_id === (int) $user->id || $organizer->hasRole($user, ['owner', 'finance'])),
            'Only organizer owners or finance managers can request payouts.'
        );

        $validated = $request->validate([
            'amount' => 'required|numeric|min:1000',
            'payment_method' => 'required|in:mobile_money,bank_transfer',
            'payment_details' => 'required|string|max:255',
        ]);

        // Acquire row lock on Organizer inside a transaction to prevent concurrent double-withdrawals.
        $outcome = DB::transaction(function () use ($organizer, $validated) {
            $locked = Organizer::whereKey($organizer->id)->lockForUpdate()->firstOrFail();
            $available = (float) $locked->getAvailableBalance();

            if ((float) $validated['amount'] > $available) {
                return ['error' => 'Requested amount exceeds your available balance (UGX '.number_format($available).').'];
            }

            $payout = $locked->payoutRequests()->create([
                'amount' => $validated['amount'],
                'payment_method' => $validated['payment_method'],
                'payment_details' => $validated['payment_details'],
                'status' => 'pending',
            ]);

            return [
                'payout' => $payout,
                'available_balance' => (float) $locked->getAvailableBalance(),
            ];
        });

        if (isset($outcome['error'])) {
            return $this->fail($outcome['error'], [], 422);
        }

        $payout = $outcome['payout'];

        return $this->ok('Payout request submitted for admin approval.', [
            'payout' => [
                'id' => (int) $payout->id,
                'amount' => (float) $payout->amount,
                'payment_method' => $payout->payment_method,
                'payment_details' => $payout->payment_details,
                'status' => $payout->status,
                'created_at' => optional($payout->created_at)->toIso8601String(),
            ],
            'available_balance' => $outcome['available_balance'],
        ], 201);
    }

    /**
     * POST /api/v1/organizer/promos — Create a promo code.
     */
    public function storePromo(Request $request): JsonResponse
    {
        $user = $request->user();
        $organizer = Organizer::forManagingUser($user);
        $this->abortUnless(
            $organizer && ((int) $organizer->user_id === (int) $user->id || $organizer->hasRole($user, ['owner', 'editor'])),
            'You must be an organizer owner or editor to create promo codes.'
        );

        $validated = $request->validate([
            'code' => 'required|string|max:40',
            'discount_type' => 'required|in:percentage,fixed',
            'discount_amount' => 'required|numeric|min:1',
            'event_id' => 'nullable|exists:events,id',
            'usage_limit' => 'nullable|integer|min:1',
            'expires_at' => 'nullable|date',
        ]);

        $code = strtoupper(trim($validated['code']));
        if ($validated['discount_type'] === 'percentage' && $validated['discount_amount'] > 100) {
            return $this->fail('Percentage discount cannot exceed 100%.', [], 422);
        }

        if (! empty($validated['event_id'])) {
            $ownsEvent = $organizer->events()->whereKey($validated['event_id'])->exists();
            $this->abortUnless($ownsEvent, 'Selected event does not belong to your organization.');
        }

        if ($organizer->promoCodes()->whereRaw('UPPER(code) = ?', [$code])->exists()) {
            return $this->fail('You already have a promo code named '.$code.'.', [], 422);
        }

        $promo = $organizer->promoCodes()->create([
            'code' => $code,
            'discount_type' => $validated['discount_type'],
            'discount_amount' => $validated['discount_amount'],
            'event_id' => $validated['event_id'] ?? null,
            'usage_limit' => $validated['usage_limit'] ?? null,
            'used_count' => 0,
            'expires_at' => $validated['expires_at'] ?? null,
            'status' => true,
        ]);

        return $this->ok('Promo code created.', [
            'promo' => [
                'id' => (int) $promo->id,
                'code' => $promo->code,
                'discount_type' => $promo->discount_type,
                'discount_amount' => (float) $promo->discount_amount,
                'event_id' => $promo->event_id ? (int) $promo->event_id : null,
                'usage_limit' => $promo->usage_limit ? (int) $promo->usage_limit : null,
                'used_count' => 0,
                'expires_at' => optional($promo->expires_at)->toIso8601String(),
                'status' => (bool) $promo->status,
            ],
        ], 201);
    }

    /**
     * POST /api/v1/organizer/promos/{promo}/toggle
     */
    public function togglePromo(Request $request, PromoCode $promo): JsonResponse
    {
        $user = $request->user();
        $organizer = Organizer::forManagingUser($user);
        $this->abortUnless(
            $organizer
            && (int) $promo->organizer_id === (int) $organizer->id
            && ((int) $organizer->user_id === (int) $user->id || $organizer->hasRole($user, ['owner', 'editor'])),
            'Only organizer owners or editors can manage promo codes.'
        );

        $promo->update(['status' => ! (bool) $promo->status]);

        return $this->ok($promo->status ? 'Promo code enabled.' : 'Promo code disabled.', [
            'status' => (bool) $promo->status,
        ]);
    }

    /**
     * DELETE /api/v1/organizer/promos/{promo}
     */
    public function deletePromo(Request $request, PromoCode $promo): JsonResponse
    {
        $user = $request->user();
        $organizer = Organizer::forManagingUser($user);
        $this->abortUnless(
            $organizer
            && (int) $promo->organizer_id === (int) $organizer->id
            && ((int) $organizer->user_id === (int) $user->id || $organizer->hasRole($user, ['owner', 'editor'])),
            'Only organizer owners or editors can delete promo codes.'
        );

        $promo->delete();

        return $this->ok('Promo code deleted.');
    }

    /**
     * POST /api/v1/organizer/team — Add or update a team member by email.
     */
    public function addTeamMember(Request $request): JsonResponse
    {
        $user = $request->user();
        $organizer = Organizer::forManagingUser($user);
        $this->abortUnless(
            $organizer && ((int) $organizer->user_id === (int) $user->id || $organizer->hasRole($user, ['owner'])),
            'Only organizer owners can manage team members.'
        );

        $validated = $request->validate([
            'email' => 'required|email',
            'role' => 'required|in:owner,editor,finance,support',
        ]);

        $memberUser = User::where('email', $validated['email'])->first();
        if (! $memberUser) {
            return $this->fail('No Akavaako account found for that email.', [], 422);
        }

        $member = $organizer->members()->updateOrCreate(
            ['user_id' => $memberUser->id],
            ['role' => $validated['role']]
        );

        return $this->ok('Team member saved.', [
            'member' => [
                'id' => (int) $member->id,
                'role' => $member->role,
                'user' => UserResource::public($memberUser),
                'email' => $memberUser->email,
            ],
        ], 201);
    }

    /**
     * PUT /api/v1/organizer/team/{member}
     */
    public function updateTeamMember(Request $request, OrganizerMember $member): JsonResponse
    {
        $user = $request->user();
        $organizer = $member->organizer;
        $this->abortUnless(
            $organizer && ((int) $organizer->user_id === (int) $user->id || $organizer->hasRole($user, ['owner'])),
            'Only organizer owners can update team roles.'
        );

        $validated = $request->validate([
            'role' => 'required|in:owner,editor,finance,support',
        ]);

        if ((int) $member->user_id === (int) $organizer->user_id && $validated['role'] !== 'owner') {
            return $this->fail('The primary organizer owner cannot be demoted.', [], 422);
        }

        if ($member->role === 'owner' && $validated['role'] !== 'owner'
            && $organizer->members()->where('role', 'owner')->count() <= 1) {
            return $this->fail('You must keep at least one owner.', [], 422);
        }

        $member->update(['role' => $validated['role']]);

        return $this->ok('Team role updated.', ['role' => $member->role]);
    }

    /**
     * DELETE /api/v1/organizer/team/{member}
     */
    public function removeTeamMember(Request $request, OrganizerMember $member): JsonResponse
    {
        $user = $request->user();
        $organizer = $member->organizer;
        $this->abortUnless(
            $organizer && ((int) $organizer->user_id === (int) $user->id || $organizer->hasRole($user, ['owner'])),
            'Only organizer owners can remove team members.'
        );

        if ((int) $member->user_id === (int) $organizer->user_id) {
            return $this->fail('The primary organizer owner cannot be removed.', [], 422);
        }

        if ($member->role === 'owner' && $organizer->members()->where('role', 'owner')->count() <= 1) {
            return $this->fail('You must keep at least one owner.', [], 422);
        }

        $member->delete();

        return $this->ok('Team member removed.');
    }

    /**
     * POST /api/v1/organizers/{organizer}/follow
     */
    public function follow(Request $request, Organizer $organizer): JsonResponse
    {
        $user = $request->user();
        $already = $organizer->followers()->where('user_id', $user->id)->exists();

        if ($already) {
            $organizer->followers()->detach($user->id);
            $status = 'unfollowed';
        } else {
            $organizer->followers()->syncWithoutDetaching([$user->id]);

            if ($organizer->user && (int) $organizer->user_id !== (int) $user->id) {
                Notification::record(
                    'follow',
                    $organizer->user,
                    'New follower',
                    ($user->full_name ?: 'Someone').' is now following '.$organizer->business_name.'.',
                    $user,
                    $user,
                    ['organizer_id' => (int) $organizer->id, 'business_name' => $organizer->business_name]
                );
            }

            $status = 'followed';
        }

        return $this->ok('Follow state updated.', [
            'status' => $status,
            'is_following' => $status === 'followed',
            'followers_count' => (int) $organizer->followers()->count(),
        ]);
    }

    private function resolveRole(Organizer $organizer, User $user): string
    {
        if ((int) $organizer->user_id === (int) $user->id) {
            return 'owner';
        }

        return (string) ($organizer->members()->where('user_id', $user->id)->value('role') ?? 'support');
    }

    /**
     * Batch per-event ticket sales & check-in counts for Organizer Studio cards.
     *
     * @param  int[]  $eventIds
     * @return array<int, array{tickets_sold: int, checked_in: int}>
     */
    private function buildEventMetrics(array $eventIds): array
    {
        if (empty($eventIds)) {
            return [];
        }

        $soldRows = TicketPurchase::whereIn('event_id', $eventIds)
            ->where('status', 'paid')
            ->where('quantity', '>', 0)
            ->selectRaw('event_id, SUM(quantity) as sold')
            ->groupBy('event_id')
            ->pluck('sold', 'event_id');

        $checkedRows = TicketCheckIn::whereIn('event_id', $eventIds)
            ->selectRaw('event_id, COUNT(*) as checked')
            ->groupBy('event_id')
            ->pluck('checked', 'event_id');

        $metrics = [];
        foreach ($eventIds as $id) {
            $metrics[(int) $id] = [
                'tickets_sold' => (int) ($soldRows[$id] ?? 0),
                'checked_in' => (int) ($checkedRows[$id] ?? 0),
            ];
        }

        return $metrics;
    }
}
