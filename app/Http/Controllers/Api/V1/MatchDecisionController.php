<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\MatchRequest;
use App\Models\Notification;
use App\Services\MatchConversationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MatchDecisionController extends MatchRequestController
{
    public function decide(Request $request, MatchRequest $matchRequest): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless(
            (int) $matchRequest->recipient_id === (int) $user->id,
            'You may only decide your own incoming requests.'
        );

        $validated = $request->validate([
            'decision' => 'required|in:accepted,declined',
        ]);

        if (! $matchRequest->isPending()) {
            return $this->fail('This request has already been decided.');
        }

        $decision = $validated['decision'];
        $conversations = app(MatchConversationService::class);

        $result = \Illuminate\Support\Facades\DB::transaction(function () use ($matchRequest, $decision, $user, $conversations) {
            $matchRequest->update([
                'status' => $decision,
                'decided_at' => now(),
            ]);

            Notification::record(
                'match_decision',
                $matchRequest->requester,
                $decision === 'accepted' ? 'Match accepted' : 'Match declined',
                ($user->full_name ?: 'Someone').' '.$decision.' your match request.',
                $matchRequest,
                $user,
                ['request_id' => (int) $matchRequest->id, 'decision' => $decision],
                $decision === 'accepted' ? 'success' : 'info'
            );

            if ($decision !== 'accepted') {
                return ['conversation_id' => null, 'match_id' => null];
            }

            // Accepting opens a temporary match chat, not a permanent DM. The pair must
            // both confirm before anything reaches the ordinary Messages inbox.
            $event = $matchRequest->event;

            if ($matchRequest->target_type === 'group' && $matchRequest->matching_group_id) {
                $match = $conversations->createGroupMatch(
                    $event,
                    $matchRequest->requester,
                    $matchRequest->group,
                    $matchRequest
                );
            } else {
                $match = $conversations->createIndividualMatch(
                    $event,
                    $matchRequest->requester,
                    $matchRequest->recipient,
                    $matchRequest
                );
            }

            return [
                'conversation_id' => (int) $match->conversation_id,
                'match_id' => (int) $match->id,
            ];
        });

        return $this->ok('Request decided.', $result);
    }

    public function cancel(Request $request, MatchRequest $matchRequest): JsonResponse
    {
        $this->abortUnless(
            (int) $matchRequest->requester_id === (int) $request->user()->id,
            'You may only cancel your own requests.'
        );

        if (! $matchRequest->isPending()) {
            return $this->fail('Only pending requests can be canceled.');
        }

        $matchRequest->update(['status' => MatchRequest::STATUS_CANCELED]);

        return $this->ok('Request canceled.');
    }

    public function report(Request $request, MatchRequest $matchRequest): JsonResponse
    {
        $user = $request->user();
        $this->abortUnless(
            (int) $matchRequest->recipient_id === (int) $user->id
            || (int) $matchRequest->requester_id === (int) $user->id,
            'You are not part of this request.'
        );

        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $matchRequest->update([
            'reported' => true,
            'report_reason' => $validated['reason'] ?? null,
        ]);

        return $this->ok('Report received. Our team will review this.');
    }
}
