<?php

namespace App\Services;

use App\Events\ChatCallSignal;
use App\Models\ChatCall;
use App\Models\Conversation;
use App\Models\Notification;
use App\Models\User;
use App\Services\Pulse\LiveKitStreamingProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class ChatCallService
{
    public const RING_TIMEOUT_SECONDS = 90;

    public function __construct(
        private readonly LiveKitStreamingProvider $livekit
    ) {
    }

    /**
     * @return array{call: ChatCall, credentials: array<string,mixed>}
     */
    public function initiate(Conversation $conversation, User $caller, string $callType = ChatCall::TYPE_VOICE): array
    {
        $callType = $callType === ChatCall::TYPE_VIDEO ? ChatCall::TYPE_VIDEO : ChatCall::TYPE_VOICE;

        $otherIds = $conversation->participants()
            ->where('user_id', '!=', $caller->id)
            ->whereNull('deleted_at')
            ->whereNull('banned_at')
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->values();

        if ($otherIds->isEmpty()) {
            throw new RuntimeException('There is no other participant available to call in this chat.');
        }

        // Block check for 1:1 chats.
        if (! $conversation->is_group) {
            $blocked = DB::table('user_blocks')
                ->where(fn ($q) => $q->where('blocker_id', $caller->id)->whereIn('blocked_id', $otherIds))
                ->orWhere(fn ($q) => $q->whereIn('blocker_id', $otherIds)->where('blocked_id', $caller->id))
                ->exists();
            if ($blocked) {
                throw new RuntimeException('You cannot call this user.');
            }
        }

        $calleeId = $conversation->is_group ? null : (int) $otherIds->first();

        $call = DB::transaction(function () use ($conversation, $caller, $calleeId, $callType) {
            // Expire any stale ringing calls older than RING_TIMEOUT_SECONDS in this thread.
            ChatCall::where('conversation_id', $conversation->id)
                ->where('status', ChatCall::STATUS_RINGING)
                ->where('created_at', '<', now()->subSeconds(self::RING_TIMEOUT_SECONDS))
                ->update([
                    'status' => ChatCall::STATUS_MISSED,
                    'ended_at' => now(),
                ]);

            // Prevent duplicate concurrent calls for this conversation or busy 1:1 callee.
            $existingInThread = ChatCall::where('conversation_id', $conversation->id)
                ->whereIn('status', [ChatCall::STATUS_RINGING, ChatCall::STATUS_ACTIVE])
                ->lockForUpdate()
                ->exists();
            if ($existingInThread) {
                throw new RuntimeException('There is already an active call in this conversation.');
            }

            if ($calleeId !== null) {
                $calleeBusy = ChatCall::whereIn('status', [ChatCall::STATUS_RINGING, ChatCall::STATUS_ACTIVE])
                    ->where('created_at', '>=', now()->subHours(4))
                    ->where(function ($q) use ($calleeId) {
                        $q->where('caller_id', $calleeId)->orWhere('callee_id', $calleeId);
                    })
                    ->exists();
                if ($calleeBusy) {
                    throw new RuntimeException('This user is currently on another call.');
                }
            }

            $uuid = (string) Str::uuid();
            $roomName = 'akv-call-'.$conversation->id.'-'.substr(str_replace('-', '', $uuid), 0, 12);

            return ChatCall::create([
                'uuid' => $uuid,
                'conversation_id' => $conversation->id,
                'caller_id' => $caller->id,
                'callee_id' => $calleeId,
                'call_type' => $callType,
                'status' => ChatCall::STATUS_RINGING,
                'room_name' => $roomName,
                'started_at' => now(),
            ]);
        });

        $call->load(['caller', 'callee']);

        $credentials = $this->livekit->issueCallParticipantGrant($call->room_name, $caller, $callType);

        // Broadcast to all other participants (works for both 1:1 and group calls).
        $this->safeBroadcast($call, 'initiated', $otherIds->all());

        $recipients = User::whereIn('id', $otherIds->all())->get();
        foreach ($recipients as $recipient) {
            Notification::record(
                'incoming_call',
                $recipient,
                $callType === ChatCall::TYPE_VIDEO ? 'Incoming Video Call' : 'Incoming Voice Call',
                ($caller->full_name ?: $caller->username).' is calling you on Akavaako.',
                $conversation,
                $caller,
                ['conversation_id' => (int) $conversation->id, 'call_id' => (int) $call->id, 'call_type' => $callType],
                'info'
            );
        }

        return [
            'call' => $call,
            'credentials' => $credentials,
        ];
    }

    /**
     * @return array{call: ChatCall, credentials: array<string,mixed>}
     */
    public function accept(ChatCall $call, User $user): array
    {
        $updated = DB::transaction(function () use ($call, $user) {
            /** @var ChatCall $locked */
            $locked = ChatCall::whereKey($call->id)->lockForUpdate()->firstOrFail();

            if ($locked->isTerminal()) {
                throw new RuntimeException('This call has already ended.');
            }

            if ((int) $locked->caller_id === (int) $user->id && $locked->status === ChatCall::STATUS_RINGING) {
                throw new RuntimeException('You cannot accept your own outgoing call.');
            }

            if ($locked->status === ChatCall::STATUS_RINGING
                && $locked->created_at
                && $locked->created_at->lt(now()->subSeconds(self::RING_TIMEOUT_SECONDS))) {
                $locked->update([
                    'status' => ChatCall::STATUS_MISSED,
                    'ended_at' => now(),
                ]);
                throw new RuntimeException('This call has expired.');
            }

            if ($locked->status === ChatCall::STATUS_RINGING) {
                $locked->update([
                    'status' => ChatCall::STATUS_ACTIVE,
                    'answered_at' => now(),
                ]);
            }

            return $locked->fresh(['caller', 'callee']);
        });

        $credentials = $this->livekit->issueCallParticipantGrant($updated->room_name, $user, $updated->call_type);
        $this->safeBroadcast($updated, 'accepted', $this->participantIds($updated));

        return [
            'call' => $updated,
            'credentials' => $credentials,
        ];
    }

    /**
     * Invite another Akavaako user to join an ongoing/ringing call.
     * Adds them to the conversation if needed and rings their device via ChatCallSignal.
     */
    public function invite(ChatCall $call, User $inviter, User $invitee): ChatCall
    {
        if ($call->isTerminal()) {
            throw new RuntimeException('This call has already ended.');
        }

        if ((int) $inviter->id === (int) $invitee->id) {
            throw new RuntimeException('You are already in this call.');
        }

        if ($inviter->hasBlocked($invitee->id) || $invitee->hasBlocked($inviter->id)) {
            throw new RuntimeException('You cannot invite this user.');
        }

        $conversation = $call->conversation;
        if ($conversation) {
            $already = $conversation->participants()
                ->where('user_id', $invitee->id)
                ->whereNull('deleted_at')
                ->whereNull('banned_at')
                ->exists();
            if (! $already) {
                $conversation->participants()->updateOrCreate(
                    ['user_id' => $invitee->id],
                    ['role' => 'member', 'deleted_at' => null]
                );
            }
        }

        $call->loadMissing(['caller', 'callee', 'conversation']);

        $this->safeBroadcast($call, 'invited', [(int) $invitee->id]);

        Notification::record(
            'incoming_call',
            $invitee,
            $call->call_type === ChatCall::TYPE_VIDEO ? 'Video Call Invite' : 'Voice Call Invite',
            ($inviter->full_name ?: $inviter->username).' invited you to join a call on Akavaako.',
            $conversation ?? $call,
            $inviter,
            ['conversation_id' => (int) $call->conversation_id, 'call_id' => (int) $call->id, 'call_type' => $call->call_type],
            'info'
        );

        return $call;
    }

    public function decline(ChatCall $call, User $user): ChatCall
    {
        $result = DB::transaction(function () use ($call, $user) {
            /** @var ChatCall $locked */
            $locked = ChatCall::whereKey($call->id)->lockForUpdate()->firstOrFail();

            if ($locked->isTerminal()) {
                return ['call' => $locked->load(['caller', 'callee']), 'changed' => false];
            }

            $locked->update([
                'status' => ChatCall::STATUS_DECLINED,
                'ended_at' => now(),
                'ended_by' => $user->id,
            ]);

            return ['call' => $locked->fresh(['caller', 'callee', 'conversation']), 'changed' => true];
        });

        if ($result['changed']) {
            $this->recordCallLogMessage($result['call']);
            $this->safeBroadcast($result['call'], 'declined', $this->participantIds($result['call']));
        }

        return $result['call'];
    }

    public function end(ChatCall $call, User $user): ChatCall
    {
        $result = DB::transaction(function () use ($call, $user) {
            /** @var ChatCall $locked */
            $locked = ChatCall::whereKey($call->id)->lockForUpdate()->firstOrFail();

            if ($locked->isTerminal()) {
                return ['call' => $locked->load(['caller', 'callee']), 'changed' => false, 'status' => $locked->status];
            }

            $wasActive = $locked->status === ChatCall::STATUS_ACTIVE && $locked->answered_at !== null;
            $endedAt = now();
            $duration = $wasActive ? max(1, (int) $locked->answered_at->diffInSeconds($endedAt)) : 0;

            $nextStatus = $wasActive
                ? ChatCall::STATUS_ENDED
                : ((int) $locked->caller_id === (int) $user->id ? ChatCall::STATUS_CANCELLED : ChatCall::STATUS_MISSED);

            $locked->update([
                'status' => $nextStatus,
                'ended_at' => $endedAt,
                'duration_seconds' => $duration,
                'ended_by' => $user->id,
            ]);

            return ['call' => $locked->fresh(['caller', 'callee', 'conversation']), 'changed' => true, 'status' => $nextStatus];
        });

        $updated = $result['call'];

        if ($result['changed']) {
            $this->recordCallLogMessage($updated);
            if (in_array($result['status'], [ChatCall::STATUS_CANCELLED, ChatCall::STATUS_MISSED], true)
                && $updated->callee
                && $updated->caller
                && (int) $updated->callee_id !== (int) $updated->caller_id) {
                $label = $updated->call_type === ChatCall::TYPE_VIDEO ? 'video call' : 'voice call';
                Notification::record(
                    'missed_call',
                    $updated->callee,
                    'Missed '.$label,
                    'You missed a '.$label.' from '.($updated->caller->full_name ?: $updated->caller->username).'.',
                    $updated->conversation,
                    $updated->caller,
                    ['conversation_id' => (int) $updated->conversation_id, 'call_id' => (int) $updated->id, 'call_type' => $updated->call_type],
                    'warning'
                );
            }
            $this->safeBroadcast($updated, 'ended', $this->participantIds($updated));
        }

        return $updated;
    }

    /**
     * @return int[]
     */
    private function participantIds(ChatCall $call): array
    {
        if (! $call->conversation_id) {
            return [];
        }

        return DB::table('conversation_participants')
            ->where('conversation_id', $call->conversation_id)
            ->whereNull('deleted_at')
            ->whereNull('banned_at')
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function recordCallLogMessage(ChatCall $call): void
    {
        if (! $call->conversation) {
            return;
        }

        $label = $call->call_type === ChatCall::TYPE_VIDEO ? 'Video call' : 'Voice call';
        if ($call->status === ChatCall::STATUS_ENDED && $call->duration_seconds > 0) {
            $mins = intdiv($call->duration_seconds, 60);
            $secs = $call->duration_seconds % 60;
            $body = sprintf('%s · %d:%02d', $label, $mins, $secs);
        } elseif ($call->status === ChatCall::STATUS_DECLINED) {
            $body = "{$label} declined";
        } else {
            $body = "Missed {$label}";
        }

        $call->conversation->messages()->create([
            'sender_id' => $call->caller_id,
            'type' => 'call',
            'body' => $body,
        ]);
    }

    /**
     * @param  int[]  $targetUserIds
     */
    private function safeBroadcast(ChatCall $call, string $action, array $targetUserIds = []): void
    {
        try {
            broadcast(new ChatCallSignal($call, $action, $targetUserIds));
        } catch (\Throwable $e) {
            Log::debug('ChatCallSignal broadcast skipped', ['error' => $e->getMessage()]);
        }
    }
}
