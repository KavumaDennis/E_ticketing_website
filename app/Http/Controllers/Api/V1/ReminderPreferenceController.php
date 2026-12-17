<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\ReminderPreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReminderPreferenceController extends ApiController
{
    public function show(Request $request): JsonResponse
    {
        $prefs = $this->forUser($request->user()->id);

        return $this->ok('Reminder preferences retrieved.', [
            'preferences' => $this->shape($prefs),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => 'sometimes|boolean',
            'count' => 'sometimes|integer|in:'.implode(',', ReminderPreference::ALLOWED_COUNTS),
            'start_hour' => 'sometimes|integer|min:0|max:23',
            'end_hour' => 'sometimes|integer|min:1|max:24',
            'sound_enabled' => 'sometimes|boolean',
            'timezone' => 'sometimes|string|timezone',
            'quiet_hours_enabled' => 'sometimes|boolean',
            'quiet_start_hour' => 'sometimes|integer|min:0|max:23',
            'quiet_end_hour' => 'sometimes|integer|min:0|max:23',
            'permission_status' => 'sometimes|string|in:'.implode(',', ReminderPreference::PERMISSION_STATUSES),
        ]);

        $prefs = $this->forUser($request->user()->id);

        $start = $validated['start_hour'] ?? $prefs->start_hour;
        $end = $validated['end_hour'] ?? $prefs->end_hour;

        if ($end <= $start) {
            return $this->invalid('Reminder window end must be after start.', 'end_hour');
        }

        $quietEnabled = $validated['quiet_hours_enabled'] ?? $prefs->quiet_hours_enabled;
        $quietStart = $validated['quiet_start_hour'] ?? $prefs->quiet_start_hour;
        $quietEnd = $validated['quiet_end_hour'] ?? $prefs->quiet_end_hour;

        if ($quietEnabled && (int) $quietStart === (int) $quietEnd) {
            return $this->invalid('Quiet hours must have different start and end times.', 'quiet_end_hour');
        }

        $prefs->update($validated);
        $prefs->refresh();

        return $this->ok('Reminder preferences updated.', [
            'preferences' => $this->shape($prefs),
        ]);
    }

    private function forUser(int $userId): ReminderPreference
    {
        return ReminderPreference::firstOrCreate(
            ['user_id' => $userId],
            [
                'enabled' => true,
                'count' => 3,
                'start_hour' => 8,
                'end_hour' => 22,
                'sound_enabled' => true,
                'timezone' => ReminderPreference::DEFAULT_TIMEZONE,
                'quiet_hours_enabled' => false,
                'quiet_start_hour' => 22,
                'quiet_end_hour' => 7,
                'permission_status' => 'unknown',
            ]
        );
    }

    private function shape(ReminderPreference $prefs): array
    {
        return [
            'enabled' => (bool) $prefs->enabled,
            'count' => (int) $prefs->count,
            'start_hour' => (int) $prefs->start_hour,
            'end_hour' => (int) $prefs->end_hour,
            'sound_enabled' => (bool) $prefs->sound_enabled,
            'timezone' => (string) ($prefs->timezone ?: ReminderPreference::DEFAULT_TIMEZONE),
            'quiet_hours_enabled' => (bool) $prefs->quiet_hours_enabled,
            'quiet_start_hour' => (int) $prefs->quiet_start_hour,
            'quiet_end_hour' => (int) $prefs->quiet_end_hour,
            'permission_status' => (string) ($prefs->permission_status ?: 'unknown'),
        ];
    }

    private function invalid(string $message, string $field): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [$field => [$message]],
        ], 422);
    }
}
