<?php
namespace App\Http\Controllers;

use App\Models\SavedEvent;
use App\Models\Event;
use Illuminate\Support\Facades\Auth;

class SavedEventController extends Controller
{
    public function toggle($eventId)
    {
        $user = Auth::user();
        $event = Event::findOrFail($eventId);
        $countQuery = fn () => SavedEvent::where('user_id', $user->id)
            ->whereHas('event', fn ($q) => $q->upcoming());

        $saved = SavedEvent::where('user_id', $user->id)
            ->where('event_id', $event->id)
            ->first();

        if ($saved) {
            $saved->delete();
            $status = 'unsaved';
        } else {
            if (! $event->isUpcoming()) {
                return response()->json([
                    'error' => 'This event has expired and cannot be saved.',
                    'has_saved_events' => $countQuery()->exists(),
                    'saved_count' => $countQuery()->count(),
                ], 422);
            }

            SavedEvent::create([
                'user_id' => $user->id,
                'event_id' => $event->id
            ]);
            $status = 'saved';
        }

        // Check if user has any remaining saved events
        $hasSavedEvents = $countQuery()->exists();

        return response()->json([
            'status' => $status,
            'has_saved_events' => $hasSavedEvents,
            'saved_count' => $countQuery()->count(),
        ]);
    }
}
