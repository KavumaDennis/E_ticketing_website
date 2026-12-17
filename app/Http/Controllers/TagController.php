<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Trend;
use Illuminate\Http\Request;

class TagController extends Controller
{
    public function show(string $tag, Request $request)
    {
        $needle = '#' . $tag;

        $events = Event::upcoming()
            ->where(function ($query) use ($tag, $needle) {
                $query->where('event_name', 'like', "%{$tag}%")
                    ->orWhere('description', 'like', "%{$needle}%");
            })
            ->latest()
            ->with('organizer')
            ->take(20)
            ->get();

        $trends = Trend::where('caption', 'like', "%{$tag}%")
            ->orWhere('caption', 'like', "%{$needle}%")
            ->latest()
            ->with('user')
            ->take(20)
            ->get();

        return view('tag', [
            'tag' => $tag,
            'events' => $events,
            'trends' => $trends,
        ]);
    }
}
