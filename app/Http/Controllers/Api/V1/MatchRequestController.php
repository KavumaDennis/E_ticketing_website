<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\UserResource;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\MatchAvailability;
use App\Models\MatchRequest;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MatchRequestController extends ApiController
{
    public function send(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'recipient_id' => 'nullable|integer|exists:users,id',
            'target_type' => 'nullable|in:individual,group',
            'matching_group_id' => 'nullable|integer|exists:matching_groups,id',
            'intro' => 'nullable|string|max:500',
            'photo' => 'nullable|file|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        $targetType = $validated['target_type'] ?? 'individual';
        $matching = app(\App\Services\EventMatchingService::class);

        // Attendance is enforced here, not in the client: a purchase alone never qualifies.
        $matching->requireVerified($user, $event);

        $mine = $matching->availabilityFor($user, $event);
        $this->abortUnless(
            $mine && $mine->isDiscoverable(),
            'Complete your matching onboarding for this event before sending requests.'
        );

        if ($targetType === 'group') {
            return $this->sendToGroup($request, $event, $validated, $matching);
        }

        if (empty($validated['recipient_id'])) {
            return $this->fail('Choose an attendee to send a request to.');
        }

        $recipient = User::findOrFail($validated['recipient_id']);

        if ((int) $recipient->id === (int) $user->id) {
            return $this->fail('You cannot send a match request to yourself.');
        }

        if ($user->hasBlocked($recipient->id) || $user->isBlockedBy($recipient->id)) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot send a request to this user.',
                'errors' => [],
            ], 403);
        }

        $theirRow = $matching->availabilityFor($recipient, $event);
        $this->abortUnless(
            $theirRow && $theirRow->isDiscoverable(),
            'This attendee is not available for Event Match.'
        );

        $existing = MatchRequest::where('event_id', $event->id)
            ->where('requester_id', $user->id)
            ->where('recipient_id', $recipient->id)
            ->where('target_type', 'individual')
            ->where('status', MatchRequest::STATUS_PENDING)
            ->first();

        if ($existing && $existing->isPending()) {
            return $this->fail('You already have a pending request to this attendee.');
        }

        $matchRequest = DB::transaction(function () use ($user, $recipient, $event, $validated, $request) {
            $photoPath = null;
            if ($request->hasFile('photo')) {
                // 'local' is the private disk (storage/app/private); there is no 'private' disk configured.
                $photoPath = $request->file('photo')->store('match-requests', 'local');
            }

            return MatchRequest::create([
                'event_id' => $event->id,
                'requester_id' => $user->id,
                'recipient_id' => $recipient->id,
                'target_type' => 'individual',
                'intro' => $validated['intro'] ?? null,
                'photo_path' => $photoPath,
                'status' => MatchRequest::STATUS_PENDING,
                'expires_at' => $event->matchingEndsAt() ?? now()->addDays(7),
            ]);
        });

        Notification::record(
            'match_request',
            $recipient,
            'New match request',
            ($user->full_name ?: 'Someone').' wants to connect.',
            $matchRequest,
            $user,
            ['request_id' => (int) $matchRequest->id] + ($matchRequest->event ? $matchRequest->event->activityPreview() : [])
        );

        return $this->ok('Match request sent.', [
            'request' => $this->shape($matchRequest->load(['requester', 'event'])),
        ], 201);
    }

    private function sendToGroup(Request $request, Event $event, array $validated, \App\Services\EventMatchingService $matching): JsonResponse
    {
        $user = $request->user();

        if (empty($validated['matching_group_id'])) {
            return $this->fail('Choose a group to send a request to.');
        }

        $group = \App\Models\MatchingGroup::where('event_id', $event->id)->find($validated['matching_group_id']);

        if (! $group || ! $group->isFullyEligible()) {
            return $this->fail('This group is not fully eligible for matching yet.');
        }

        if ($group->isMember($user)) {
            return $this->fail('You are already in this group.');
        }

        $owner = User::find($group->created_by);

        if (! $owner || $user->hasBlocked($owner->id) || $user->isBlockedBy($owner->id)) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot send a request to this group.',
                'errors' => [],
            ], 403);
        }

        $existing = MatchRequest::where('event_id', $event->id)
            ->where('requester_id', $user->id)
            ->where('matching_group_id', $group->id)
            ->where('status', MatchRequest::STATUS_PENDING)
            ->first();

        if ($existing && $existing->isPending()) {
            return $this->fail('You already have a pending request to this group.');
        }

        $matchRequest = MatchRequest::create([
            'event_id' => $event->id,
            'requester_id' => $user->id,
            'recipient_id' => $owner->id,
            'target_type' => 'group',
            'matching_group_id' => $group->id,
            'intro' => $validated['intro'] ?? null,
            'status' => MatchRequest::STATUS_PENDING,
            'expires_at' => $event->matchingEndsAt() ?? now()->addDays(7),
        ]);

        Notification::record(
            'match_request',
            $owner,
            'New group match request',
            ($user->full_name ?: 'Someone').' wants to connect with "'.$group->name.'".',
            $matchRequest,
            $user,
            ['request_id' => (int) $matchRequest->id, 'group_id' => (int) $group->id] + $event->activityPreview()
        );

        return $this->ok('Match request sent.', [
            'request' => $this->shape($matchRequest->load(['requester', 'event'])),
        ], 201);
    }

    public function incoming(Request $request): JsonResponse
    {
        $user = $request->user();

        $items = MatchRequest::where('recipient_id', $user->id)
            ->where('status', MatchRequest::STATUS_PENDING)
            ->with(['requester', 'event'])
            ->latest()
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($items, 'Incoming requests retrieved.', [
            'requests' => collect($items->items())->map(fn ($row) => $this->shape($row))->values(),
        ]);
    }

    /** GET /api/v1/match/requests/outgoing — what this user sent, with its real status. */
    public function outgoing(Request $request): JsonResponse
    {
        $items = MatchRequest::where('requester_id', $request->user()->id)
            ->with(['requester', 'recipient', 'event', 'group'])
            ->latest()
            ->paginate((int) ($request->integer('per_page', 20) ?: 20));

        return $this->paged($items, 'Sent requests retrieved.', [
            'requests' => collect($items->items())->map(fn ($row) => $this->shape($row))->values(),
        ]);
    }

    protected function fail(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [],
        ], 422);
    }

    protected function shape(MatchRequest $row): array
    {
        $requester = $row->relationLoaded('requester') ? $row->requester : $row->requester()->first();
        $event = $row->relationLoaded('event') ? $row->event : $row->event()->first();

        return [
            'id' => $row->id,
            'requester' => UserResource::public($requester),
            'recipient' => UserResource::public($row->recipient),
            'event' => $event ? ['id' => $event->id, 'event_name' => $event->event_name] : null,
            'intro' => $row->intro,
            'has_photo' => (bool) $row->photo_path,
            'expires_at' => optional($row->expires_at)->toIso8601String(),
            'status' => $row->status,
            'target_type' => $row->target_type,
            'group' => $row->group ? ['id' => $row->group->id, 'name' => $row->group->name] : null,
            'is_pending' => $row->isPending(),
        ];
    }
}
