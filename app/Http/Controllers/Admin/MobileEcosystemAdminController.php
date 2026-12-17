<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AchievementDefinition;
use App\Models\ChatCall;
use App\Models\CommunityModerationAction;
use App\Models\Conversation;
use App\Models\DailyPlan;
use App\Models\Event;
use App\Models\EventCommunity;
use App\Models\EventCrowdPrompt;
use App\Models\EventHypeChallenge;
use App\Models\EventMarketingCampaign;
use App\Models\EventMatch;
use App\Models\EventPassportStamp;
use App\Models\EventSquadDrop;
use App\Models\EventWishlistItem;
use App\Models\Experience;
use App\Models\MatchingGroup;
use App\Models\MatchRequest;
use App\Models\Memory;
use App\Models\Place;
use App\Models\Postcard;
use App\Models\PromoterPayoutRequest;
use App\Models\PulseMoment;
use App\Models\PulseReport;
use App\Models\PulseStream;
use App\Models\RewardLedger;
use App\Models\RewardRedemption;
use App\Models\RewardRule;
use App\Models\Ticket;
use App\Models\TicketCheckIn;
use App\Models\TicketGiftOrder;
use App\Models\TicketTransfer;
use App\Models\User;
use App\Models\VenueClaim;
use App\Models\VibeFlashDrop;
use App\Models\VibePoll;
use App\Models\WishlistGiftPool;
use App\Services\Marketing\PromoterWalletService;
use App\Services\Pulse\PulseStreamService;
use App\Services\RewardService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class MobileEcosystemAdminController extends Controller
{
    // =========================================================================
    // 1. AKAVAAKO PULSE (Livestreams, Moments, Moderation Reports)
    // =========================================================================
    public function pulse(Request $request)
    {
        $tab = $request->get('tab', 'streams');

        $streams = Schema::hasTable('pulse_streams')
            ? PulseStream::with(['event', 'user'])->latest()->paginate(15, ['*'], 'streams_page')->withQueryString()
            : collect();

        $moments = Schema::hasTable('pulse_moments')
            ? PulseMoment::with(['event', 'user'])->latest()->paginate(15, ['*'], 'moments_page')->withQueryString()
            : collect();

        $reports = Schema::hasTable('pulse_reports')
            ? PulseReport::with(['event', 'reporter', 'reviewer'])->latest()->paginate(20, ['*'], 'reports_page')->withQueryString()
            : collect();

        $counts = [
            'live_streams' => Schema::hasTable('pulse_streams') ? PulseStream::where('status', PulseStream::STATUS_ACTIVE)->count() : 0,
            'total_streams' => Schema::hasTable('pulse_streams') ? PulseStream::count() : 0,
            'moments' => Schema::hasTable('pulse_moments') ? PulseMoment::count() : 0,
            'open_reports' => Schema::hasTable('pulse_reports') ? PulseReport::where('status', 'open')->count() : 0,
        ];

        return view('admin.pulse', compact('tab', 'streams', 'moments', 'reports', 'counts'));
    }

    public function terminateStream(Request $request, PulseStream $stream)
    {
        $reason = $request->input('reason', 'Terminated by platform administrator');
        try {
            app(PulseStreamService::class)->endStream($stream, 'admin_terminated', auth()->user());
        } catch (\Throwable $e) {
            // Fallback direct termination if provider call fails
        }
        $stream->update([
            'status' => PulseStream::STATUS_ENDED,
            'moderation_status' => PulseStream::MODERATION_TERMINATED,
            'moderated_by' => auth()->id(),
            'moderation_reason' => $reason,
            'ended_at' => $stream->ended_at ?? now(),
        ]);

        return back()->with('success', 'Livestream terminated.');
    }

    public function toggleStreamFlag(PulseStream $stream)
    {
        $stream->update(['is_sensitive' => ! (bool) $stream->is_sensitive]);

        return back()->with('success', 'Stream sensitivity updated.');
    }

    public function deleteStream(PulseStream $stream)
    {
        $stream->delete();

        return back()->with('success', 'Livestream record deleted.');
    }

    public function moderateMoment(Request $request, PulseMoment $moment)
    {
        $validated = $request->validate([
            'moderation_status' => 'required|in:approved,flagged,removed',
            'moderation_reason' => 'nullable|string|max:500',
        ]);

        $moment->update([
            'moderation_status' => $validated['moderation_status'],
            'moderated_by' => auth()->id(),
            'moderation_reason' => $validated['moderation_reason'] ?? null,
            'is_sensitive' => $request->has('is_sensitive') ? $request->boolean('is_sensitive') : $moment->is_sensitive,
        ]);

        return back()->with('success', 'PULSE moment moderation updated.');
    }

    public function deleteMoment(PulseMoment $moment)
    {
        if ($moment->media_path) {
            Storage::disk('public')->delete($moment->media_path);
        }
        if ($moment->thumbnail_path) {
            Storage::disk('public')->delete($moment->thumbnail_path);
        }
        $moment->delete();

        return back()->with('success', 'PULSE moment deleted.');
    }

    public function resolvePulseReport(Request $request, PulseReport $report)
    {
        $validated = $request->validate([
            'status' => 'required|in:resolved,dismissed',
        ]);

        $report->update([
            'status' => $validated['status'],
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        return back()->with('success', 'PULSE report marked as '.$validated['status'].'.');
    }

    // =========================================================================
    // 2. SOCIAL CONTENT HUB (Postcards, Memories, Experiences)
    // =========================================================================
    public function social(Request $request)
    {
        $tab = $request->get('tab', 'postcards');
        $search = trim((string) $request->get('search', ''));

        $postcards = collect();
        if (Schema::hasTable('postcards')) {
            $pq = Postcard::with(['user', 'event', 'place'])->withCount(['likes', 'comments', 'views']);
            if ($search !== '') {
                $pq->where('caption', 'like', "%{$search}%");
            }
            $postcards = $pq->latest()->paginate(15, ['*'], 'postcards_page')->withQueryString();
        }

        $memories = collect();
        if (Schema::hasTable('memories')) {
            $mq = Memory::with(['user', 'event'])->withCount(['media', 'postcards']);
            if ($search !== '') {
                $mq->where(function ($q) use ($search) {
                    $q->where('title', 'like', "%{$search}%")->orWhere('note', 'like', "%{$search}%");
                });
            }
            $memories = $mq->latest()->paginate(15, ['*'], 'memories_page')->withQueryString();
        }

        $experiences = Schema::hasTable('experiences')
            ? Experience::with('user')->withCount('views')->latest()->paginate(15, ['*'], 'experiences_page')->withQueryString()
            : collect();

        $counts = [
            'postcards' => Schema::hasTable('postcards') ? Postcard::count() : 0,
            'memories' => Schema::hasTable('memories') ? Memory::count() : 0,
            'experiences' => Schema::hasTable('experiences') ? Experience::count() : 0,
        ];

        return view('admin.social', compact('tab', 'search', 'postcards', 'memories', 'experiences', 'counts'));
    }

    public function updatePostcard(Request $request, Postcard $postcard)
    {
        $validated = $request->validate([
            'caption' => 'nullable|string|max:2000',
            'privacy' => 'required|in:public,followers,private',
        ]);

        $postcard->update($validated);

        return back()->with('success', 'Postcard updated.');
    }

    public function deletePostcard(Postcard $postcard)
    {
        foreach ($postcard->media as $media) {
            if ($media->path) {
                Storage::disk('public')->delete($media->path);
            }
            $media->delete();
        }
        $postcard->delete();

        return back()->with('success', 'Postcard deleted.');
    }

    public function deleteMemory(Memory $memory)
    {
        foreach ($memory->media as $media) {
            if ($media->path) {
                Storage::disk('public')->delete($media->path);
            }
            $media->delete();
        }
        $memory->delete();

        return back()->with('success', 'Memory deleted.');
    }

    public function deleteExperience(Experience $experience)
    {
        if ($experience->media_path) {
            Storage::disk('public')->delete($experience->media_path);
        }
        $experience->delete();

        return back()->with('success', 'Experience / story deleted.');
    }

    // =========================================================================
    // 3. COMMUNITIES, MESSAGING & CALLS
    // =========================================================================
    public function communities(Request $request)
    {
        $tab = $request->get('tab', 'communities');

        $communities = Schema::hasTable('event_communities')
            ? EventCommunity::with(['event', 'conversation', 'creator'])
                ->latest()
                ->paginate(15, ['*'], 'communities_page')
                ->withQueryString()
            : collect();

        $modActions = Schema::hasTable('community_moderation_actions')
            ? CommunityModerationAction::with(['community.event', 'actor', 'targetUser'])
                ->latest()
                ->paginate(20, ['*'], 'mod_page')
                ->withQueryString()
            : collect();

        $conversations = Schema::hasTable('conversations')
            ? Conversation::with(['event'])->withCount(['participants', 'messages'])
                ->latest()
                ->paginate(20, ['*'], 'conv_page')
                ->withQueryString()
            : collect();

        $calls = Schema::hasTable('chat_calls')
            ? ChatCall::with(['caller', 'callee'])
                ->latest()
                ->paginate(20, ['*'], 'calls_page')
                ->withQueryString()
            : collect();

        $counts = [
            'communities' => Schema::hasTable('event_communities') ? EventCommunity::count() : 0,
            'mod_actions' => Schema::hasTable('community_moderation_actions') ? CommunityModerationAction::count() : 0,
            'conversations' => Schema::hasTable('conversations') ? Conversation::count() : 0,
            'calls' => Schema::hasTable('chat_calls') ? ChatCall::count() : 0,
        ];

        return view('admin.communities', compact('tab', 'communities', 'modActions', 'conversations', 'calls', 'counts'));
    }

    public function updateCommunity(Request $request, EventCommunity $community)
    {
        $community->update([
            'is_enabled' => $request->boolean('is_enabled'),
            'announcement_only' => $request->boolean('announcement_only'),
            'archived_at' => $request->boolean('is_archived') ? ($community->archived_at ?? now()) : null,
        ]);

        return back()->with('success', 'Event community settings updated.');
    }

    public function deleteCommunity(EventCommunity $community)
    {
        $community->delete();

        return back()->with('success', 'Event community deleted.');
    }

    public function deleteConversation(Conversation $conversation)
    {
        $conversation->delete();

        return back()->with('success', 'Conversation deleted.');
    }

    public function endCall(ChatCall $call)
    {
        $call->update([
            'status' => 'ended',
            'ended_at' => now(),
            'ended_by' => auth()->id(),
        ]);

        return back()->with('success', 'Call marked as ended.');
    }

    // =========================================================================
    // 4. EVENT MATCH (Matches, Requests & Reports, Matching Groups)
    // =========================================================================
    public function matches(Request $request)
    {
        $tab = $request->get('tab', 'matches');

        $matches = Schema::hasTable('event_matches')
            ? EventMatch::with(['event', 'requester', 'recipient', 'group'])
                ->latest()
                ->paginate(20, ['*'], 'matches_page')
                ->withQueryString()
            : collect();

        $requests = Schema::hasTable('match_requests')
            ? MatchRequest::with(['event', 'requester', 'recipient'])
                ->orderByDesc('reported')
                ->latest()
                ->paginate(20, ['*'], 'requests_page')
                ->withQueryString()
            : collect();

        $groups = Schema::hasTable('matching_groups')
            ? MatchingGroup::with(['event', 'creator'])->withCount('members')
                ->latest()
                ->paginate(20, ['*'], 'groups_page')
                ->withQueryString()
            : collect();

        $counts = [
            'matches' => Schema::hasTable('event_matches') ? EventMatch::count() : 0,
            'reported_requests' => Schema::hasTable('match_requests') ? MatchRequest::where('reported', true)->count() : 0,
            'requests' => Schema::hasTable('match_requests') ? MatchRequest::count() : 0,
            'groups' => Schema::hasTable('matching_groups') ? MatchingGroup::count() : 0,
        ];

        return view('admin.matches', compact('tab', 'matches', 'requests', 'groups', 'counts'));
    }

    public function endMatch(EventMatch $match)
    {
        $match->update([
            'status' => EventMatch::STATUS_ENDED,
            'ended_at' => now(),
            'ended_by' => auth()->id(),
        ]);

        return back()->with('success', 'Match ended by administrator.');
    }

    public function deleteMatch(EventMatch $match)
    {
        $match->delete();

        return back()->with('success', 'Match deleted.');
    }

    public function dismissMatchReport(MatchRequest $matchRequest)
    {
        $matchRequest->update([
            'reported' => false,
            'report_reason' => null,
        ]);

        return back()->with('success', 'Match request report cleared.');
    }

    public function deleteMatchRequest(MatchRequest $matchRequest)
    {
        $matchRequest->delete();

        return back()->with('success', 'Match request deleted.');
    }

    public function closeMatchingGroup(MatchingGroup $group)
    {
        $group->update(['status' => MatchingGroup::STATUS_CLOSED]);

        return back()->with('success', 'Matching group closed.');
    }

    public function deleteMatchingGroup(MatchingGroup $group)
    {
        $group->delete();

        return back()->with('success', 'Matching group deleted.');
    }

    // =========================================================================
    // 5. PLACES, VENUE CLAIMS & DAILY PLANS
    // =========================================================================
    public function places(Request $request)
    {
        $tab = $request->get('tab', 'places');

        $places = Schema::hasTable('places')
            ? Place::withCount(['claims', 'dailyPlans'])->latest()->paginate(20, ['*'], 'places_page')->withQueryString()
            : collect();

        $claims = Schema::hasTable('venue_claims')
            ? VenueClaim::with(['place', 'user'])->latest()->paginate(20, ['*'], 'claims_page')->withQueryString()
            : collect();

        $plans = Schema::hasTable('daily_plans')
            ? DailyPlan::with(['user', 'event', 'place'])->latest()->paginate(20, ['*'], 'plans_page')->withQueryString()
            : collect();

        $counts = [
            'places' => Schema::hasTable('places') ? Place::count() : 0,
            'pending_claims' => Schema::hasTable('venue_claims') ? VenueClaim::where('status', VenueClaim::STATUS_PENDING)->count() : 0,
            'plans' => Schema::hasTable('daily_plans') ? DailyPlan::count() : 0,
        ];

        return view('admin.places', compact('tab', 'places', 'claims', 'plans', 'counts'));
    }

    public function storePlace(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'category' => 'required|string|max:120',
            'area' => 'nullable|string|max:120',
            'address' => 'nullable|string|max:255',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'photo_url' => 'nullable|string|max:500',
            'description' => 'nullable|string|max:2000',
        ]);

        $validated['trending'] = $request->boolean('trending');
        $validated['claimed'] = $request->boolean('claimed');

        Place::create($validated);

        return back()->with('success', 'Place created.');
    }

    public function updatePlace(Request $request, Place $place)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'category' => 'required|string|max:120',
            'area' => 'nullable|string|max:120',
            'address' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:2000',
        ]);

        $validated['trending'] = $request->boolean('trending');
        $validated['claimed'] = $request->boolean('claimed');

        $place->update($validated);

        return back()->with('success', 'Place updated.');
    }

    public function deletePlace(Place $place)
    {
        $place->delete();

        return back()->with('success', 'Place deleted.');
    }

    public function decideVenueClaim(Request $request, VenueClaim $claim)
    {
        $validated = $request->validate([
            'status' => 'required|in:approved,rejected',
        ]);

        $claim->update(['status' => $validated['status']]);

        if ($validated['status'] === VenueClaim::STATUS_APPROVED && $claim->place) {
            $claim->place->update([
                'claimed' => true,
                'claimed_by' => $claim->user_id,
            ]);
        }

        return back()->with('success', 'Venue claim marked as '.$validated['status'].'.');
    }

    public function deleteVenueClaim(VenueClaim $claim)
    {
        $claim->delete();

        return back()->with('success', 'Venue claim deleted.');
    }

    public function toggleDailyPlanHidden(DailyPlan $plan)
    {
        $plan->update(['hidden' => ! (bool) $plan->hidden]);

        return back()->with('success', $plan->hidden ? 'Daily plan hidden.' : 'Daily plan visible.');
    }

    public function deleteDailyPlan(DailyPlan $plan)
    {
        $plan->delete();

        return back()->with('success', 'Daily plan deleted.');
    }

    // =========================================================================
    // 6. WISHLISTS, TICKET GIFTS & CHIP-IN POOLS
    // =========================================================================
    public function wishlists(Request $request)
    {
        $tab = $request->get('tab', 'items');

        $items = Schema::hasTable('event_wishlist_items')
            ? EventWishlistItem::with(['user', 'event', 'fulfilledBy'])
                ->latest()
                ->paginate(20, ['*'], 'items_page')
                ->withQueryString()
            : collect();

        $gifts = Schema::hasTable('ticket_gift_orders')
            ? TicketGiftOrder::with(['gifter', 'recipient'])
                ->latest()
                ->paginate(20, ['*'], 'gifts_page')
                ->withQueryString()
            : collect();

        $pools = Schema::hasTable('wishlist_gift_pools')
            ? WishlistGiftPool::with(['recipient', 'event'])->withCount('contributions')
                ->latest()
                ->paginate(20, ['*'], 'pools_page')
                ->withQueryString()
            : collect();

        $counts = [
            'items' => Schema::hasTable('event_wishlist_items') ? EventWishlistItem::count() : 0,
            'gifts' => Schema::hasTable('ticket_gift_orders') ? TicketGiftOrder::count() : 0,
            'pools' => Schema::hasTable('wishlist_gift_pools') ? WishlistGiftPool::count() : 0,
        ];

        return view('admin.wishlists', compact('tab', 'items', 'gifts', 'pools', 'counts'));
    }

    public function deleteWishlistItem(EventWishlistItem $item)
    {
        $item->delete();

        return back()->with('success', 'Wishlist item deleted.');
    }

    public function updateWishlistPoolStatus(Request $request, WishlistGiftPool $pool)
    {
        $validated = $request->validate([
            'status' => 'required|in:open,funded,expired',
        ]);

        $pool->update($validated);

        return back()->with('success', 'Gift pool status updated.');
    }

    public function deleteWishlistPool(WishlistGiftPool $pool)
    {
        $pool->delete();

        return back()->with('success', 'Gift pool deleted.');
    }

    // =========================================================================
    // 7. FAN MARKETING, PROMOTER PAYOUTS, HYPE CHALLENGES & SQUAD DROPS
    // =========================================================================
    public function marketing(Request $request)
    {
        $tab = $request->get('tab', 'payouts');

        $promoterPayouts = Schema::hasTable('promoter_payout_requests')
            ? PromoterPayoutRequest::with(['user', 'processor'])
                ->latest()
                ->paginate(20, ['*'], 'payouts_page')
                ->withQueryString()
            : collect();

        $campaigns = Schema::hasTable('event_marketing_campaigns')
            ? EventMarketingCampaign::with('event.organizer')
                ->latest()
                ->paginate(20, ['*'], 'campaigns_page')
                ->withQueryString()
            : collect();

        $challenges = Schema::hasTable('event_hype_challenges')
            ? EventHypeChallenge::with(['event', 'creator'])->withCount('entries')
                ->latest()
                ->paginate(20, ['*'], 'challenges_page')
                ->withQueryString()
            : collect();

        $squads = Schema::hasTable('event_squad_drops')
            ? EventSquadDrop::with(['event', 'leader'])->withCount('members')
                ->latest()
                ->paginate(20, ['*'], 'squads_page')
                ->withQueryString()
            : collect();

        $counts = [
            'pending_payouts' => Schema::hasTable('promoter_payout_requests') ? PromoterPayoutRequest::where('status', 'pending')->count() : 0,
            'campaigns' => Schema::hasTable('event_marketing_campaigns') ? EventMarketingCampaign::count() : 0,
            'challenges' => Schema::hasTable('event_hype_challenges') ? EventHypeChallenge::count() : 0,
            'squads' => Schema::hasTable('event_squad_drops') ? EventSquadDrop::count() : 0,
        ];

        return view('admin.marketing', compact('tab', 'promoterPayouts', 'campaigns', 'challenges', 'squads', 'counts'));
    }

    public function decidePromoterPayout(Request $request, PromoterPayoutRequest $payout, PromoterWalletService $wallet)
    {
        $validated = $request->validate([
            'status' => 'required|in:processing,paid,rejected',
            'provider_reference' => 'nullable|string|max:120',
            'admin_note' => 'nullable|string|max:255',
        ]);

        try {
            $wallet->decidePayout(
                $payout,
                auth()->user(),
                $validated['status'],
                $validated['provider_reference'] ?? null,
                $validated['admin_note'] ?? null
            );
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Promoter payout updated to '.$validated['status'].'.');
    }

    public function updateMarketingCampaign(Request $request, EventMarketingCampaign $campaign)
    {
        $validated = $request->validate([
            'commission_percent' => 'required|numeric|min:0|max:50',
            'commission_fixed_ugx' => 'required|numeric|min:0',
            'token_bonus_per_sale' => 'required|integer|min:0',
            'max_promoter_budget_ugx' => 'nullable|numeric|min:0',
            'clearing_policy' => 'required|in:instant,after_event,7_days',
        ]);

        $campaign->update(array_merge($validated, [
            'is_enabled' => $request->boolean('is_enabled'),
        ]));

        return back()->with('success', 'Marketing campaign updated.');
    }

    public function updateHypeChallengeStatus(Request $request, EventHypeChallenge $challenge)
    {
        $validated = $request->validate([
            'status' => 'required|in:draft,active,ended',
        ]);

        $challenge->update($validated);

        return back()->with('success', 'Hype challenge status updated.');
    }

    public function deleteHypeChallenge(EventHypeChallenge $challenge)
    {
        $challenge->delete();

        return back()->with('success', 'Hype challenge deleted.');
    }

    public function deleteSquadDrop(EventSquadDrop $squad)
    {
        $squad->delete();

        return back()->with('success', 'Squad drop deleted.');
    }

    // =========================================================================
    // 8. VIBE MAP & LIVE ENGAGEMENT (Flash Drops, Vibe Polls, Crowd Prompts)
    // =========================================================================
    public function engagement(Request $request)
    {
        $tab = $request->get('tab', 'drops');

        $flashDrops = Schema::hasTable('vibe_flash_drops')
            ? VibeFlashDrop::with(['event', 'organizer'])->latest()->paginate(20, ['*'], 'drops_page')->withQueryString()
            : collect();

        $polls = Schema::hasTable('vibe_polls')
            ? VibePoll::with(['user', 'options'])->withCount('votes')->latest()->paginate(20, ['*'], 'polls_page')->withQueryString()
            : collect();

        $prompts = Schema::hasTable('event_crowd_prompts')
            ? EventCrowdPrompt::with(['event', 'user'])->latest()->paginate(20, ['*'], 'prompts_page')->withQueryString()
            : collect();

        $events = Event::orderByDesc('event_date')->take(60)->get(['id', 'event_name', 'organizer_id']);

        $counts = [
            'drops' => Schema::hasTable('vibe_flash_drops') ? VibeFlashDrop::count() : 0,
            'polls' => Schema::hasTable('vibe_polls') ? VibePoll::count() : 0,
            'prompts' => Schema::hasTable('event_crowd_prompts') ? EventCrowdPrompt::count() : 0,
        ];

        return view('admin.engagement', compact('tab', 'flashDrops', 'polls', 'prompts', 'events', 'counts'));
    }

    public function storeFlashDrop(Request $request)
    {
        $validated = $request->validate([
            'event_id' => 'required|exists:events,id',
            'title' => 'required|string|max:160',
            'perk_type' => 'required|string|max:60',
            'discount_percent' => 'required|integer|min:0|max:100',
            'max_claims' => 'required|integer|min:1|max:10000',
            'radius_km' => 'required|numeric|min:0.5|max:500',
            'expires_at' => 'required|date',
        ]);

        $event = Event::findOrFail($validated['event_id']);

        VibeFlashDrop::create([
            'event_id' => $event->id,
            'organizer_id' => $event->organizer_id,
            'title' => $validated['title'],
            'perk_type' => $validated['perk_type'],
            'discount_percent' => $validated['discount_percent'],
            'max_claims' => $validated['max_claims'],
            'claims_count' => 0,
            'radius_km' => $validated['radius_km'],
            'status' => VibeFlashDrop::STATUS_ACTIVE,
            'starts_at' => now(),
            'expires_at' => Carbon::parse($validated['expires_at']),
        ]);

        return back()->with('success', 'Vibe Flash Drop launched.');
    }

    public function updateFlashDropStatus(Request $request, VibeFlashDrop $drop)
    {
        $validated = $request->validate([
            'status' => 'required|in:active,ended,exhausted',
        ]);

        $drop->update($validated);

        return back()->with('success', 'Flash drop status updated.');
    }

    public function deleteFlashDrop(VibeFlashDrop $drop)
    {
        $drop->delete();

        return back()->with('success', 'Flash drop deleted.');
    }

    public function storeVibePoll(Request $request)
    {
        $validated = $request->validate([
            'question' => 'required|string|max:240',
            'city' => 'nullable|string|max:80',
            'options_text' => 'required|string',
            'expires_hours' => 'nullable|integer|min:1|max:720',
        ]);

        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $validated['options_text']))));
        if (count($lines) < 2) {
            return back()->with('error', 'Provide at least 2 poll options (one per line).');
        }

        $poll = VibePoll::create([
            'user_id' => auth()->id(),
            'question' => $validated['question'],
            'poll_type' => 'official',
            'city' => $validated['city'] ?: 'Kampala',
            'status' => 'open',
            'expires_at' => now()->addHours((int) ($validated['expires_hours'] ?? 24)),
        ]);

        foreach (array_slice($lines, 0, 6) as $label) {
            $poll->options()->create([
                'label' => mb_substr($label, 0, 120),
                'votes_count' => 0,
            ]);
        }

        return back()->with('success', 'Official Vibe Poll published.');
    }

    public function closeVibePoll(VibePoll $poll)
    {
        $poll->update(['status' => $poll->status === 'closed' ? 'open' : 'closed']);

        return back()->with('success', 'Vibe poll status toggled.');
    }

    public function deleteVibePoll(VibePoll $poll)
    {
        $poll->delete();

        return back()->with('success', 'Vibe poll deleted.');
    }

    public function deleteCrowdPrompt(EventCrowdPrompt $prompt)
    {
        $prompt->delete();

        return back()->with('success', 'Crowd prompt deleted.');
    }

    // =========================================================================
    // 9. REWARDS, ACHIEVEMENTS, LEDGER & EVENT PASSPORT
    // =========================================================================
    public function rewards(Request $request)
    {
        $tab = $request->get('tab', 'rules');

        $rules = Schema::hasTable('reward_rules')
            ? RewardRule::orderBy('sort_order')->orderBy('id')->get()
            : collect();

        $achievements = Schema::hasTable('achievement_definitions')
            ? AchievementDefinition::withCount('unlocks')->orderBy('sort_order')->orderBy('id')->get()
            : collect();

        $ledger = Schema::hasTable('reward_ledger')
            ? RewardLedger::with('user')->latest()->paginate(25, ['*'], 'ledger_page')->withQueryString()
            : collect();

        $redemptions = Schema::hasTable('reward_redemptions')
            ? RewardRedemption::with(['user', 'purchase.event'])->latest()->paginate(20, ['*'], 'redemptions_page')->withQueryString()
            : collect();

        $stamps = Schema::hasTable('event_passport_stamps')
            ? EventPassportStamp::with(['user', 'event'])->latest()->paginate(20, ['*'], 'stamps_page')->withQueryString()
            : collect();

        $counts = [
            'rules' => $rules->count(),
            'achievements' => $achievements->count(),
            'ledger' => Schema::hasTable('reward_ledger') ? RewardLedger::count() : 0,
            'stamps' => Schema::hasTable('event_passport_stamps') ? EventPassportStamp::count() : 0,
        ];

        return view('admin.rewards', compact('tab', 'rules', 'achievements', 'ledger', 'redemptions', 'stamps', 'counts'));
    }

    public function updateRewardRule(Request $request, RewardRule $rule)
    {
        $validated = $request->validate([
            'tokens' => 'required|integer|min:0|max:100000',
            'reputation' => 'required|integer|min:0|max:100000',
            'daily_cap' => 'nullable|integer|min:0',
            'max_per_user' => 'nullable|integer|min:0',
            'cooldown_hours' => 'nullable|integer|min:0',
        ]);

        $rule->update(array_merge($validated, [
            'is_active' => $request->boolean('is_active'),
        ]));

        return back()->with('success', 'Reward rule "'.$rule->name.'" updated.');
    }

    public function updateAchievement(Request $request, AchievementDefinition $achievement)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:500',
            'reputation_points' => 'required|integer|min:0|max:100000',
            'tokens' => 'required|integer|min:0|max:100000',
        ]);

        $achievement->update(array_merge($validated, [
            'is_active' => $request->boolean('is_active'),
        ]));

        return back()->with('success', 'Achievement "'.$achievement->name.'" updated.');
    }

    public function reverseLedgerEntry(RewardLedger $entry)
    {
        RewardService::reverseLedger($entry, 'Reversed by admin '.auth()->user()->first_name);

        return back()->with('success', 'Reward ledger entry reversed.');
    }

    public function deletePassportStamp(EventPassportStamp $stamp)
    {
        $stamp->delete();

        return back()->with('success', 'Event passport stamp revoked.');
    }

    // =========================================================================
    // 10. TICKETS & TRANSFERS
    // =========================================================================
    public function tickets(Request $request)
    {
        $tab = $request->get('tab', 'tickets');
        $search = trim((string) $request->get('search', ''));

        $ticketsQuery = Ticket::with(['event', 'purchase.user', 'checkIn']);
        if ($search !== '') {
            $ticketsQuery->where(function ($q) use ($search) {
                $q->where('ticket_code', 'like', "%{$search}%")
                    ->orWhereHas('event', fn ($eq) => $eq->where('event_name', 'like', "%{$search}%"));
            });
        }
        $tickets = $ticketsQuery->latest()->paginate(25, ['*'], 'tickets_page')->withQueryString();

        $transfers = Schema::hasTable('ticket_transfers')
            ? TicketTransfer::with(['ticket.event', 'sender'])->latest()->paginate(20, ['*'], 'transfers_page')->withQueryString()
            : collect();

        $counts = [
            'tickets' => Ticket::count(),
            'checked_in' => Schema::hasTable('ticket_check_ins') ? TicketCheckIn::count() : 0,
            'transfers' => Schema::hasTable('ticket_transfers') ? TicketTransfer::count() : 0,
        ];

        return view('admin.tickets', compact('tab', 'search', 'tickets', 'transfers', 'counts'));
    }

    public function toggleTicketCheckIn(Ticket $ticket)
    {
        $existing = $ticket->checkIn;
        if ($existing) {
            $existing->delete();

            return back()->with('success', 'Ticket check-in revoked.');
        }

        $holder = $ticket->holder();
        TicketCheckIn::create([
            'ticket_id' => $ticket->id,
            'event_id' => $ticket->event_id,
            'user_id' => $holder?->id ?? auth()->id(),
            'scanned_by_user_id' => auth()->id(),
            'scanned_by_role' => 'admin',
            'ticket_code' => $ticket->ticket_code,
            'note' => 'Manual admin check-in',
            'checked_in_at' => now(),
        ]);

        return back()->with('success', 'Ticket marked as checked in.');
    }

    public function deleteTicket(Ticket $ticket)
    {
        $ticket->delete();

        return back()->with('success', 'Ticket deleted.');
    }

    public function cancelTicketTransfer(TicketTransfer $transfer)
    {
        $transfer->update(['status' => 'cancelled']);

        return back()->with('success', 'Ticket transfer cancelled.');
    }
}
