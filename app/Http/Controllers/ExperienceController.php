<?php

namespace App\Http\Controllers;

use App\Models\Postcard;
use App\Models\PostcardView;
use App\Services\PostcardService;
use Illuminate\Http\Request;

class ExperienceController extends Controller
{
    public function __construct(private readonly PostcardService $postcards)
    {
    }

    /**
     * Web experiences are Postcards with kind=experience (24h lifetime).
     */
    public function store(Request $request)
    {
        $request->validate([
            'media' => 'required|file|mimes:jpg,jpeg,png,webp,mp4,webm,mov|max:20480',
            'caption' => 'nullable|string|max:255',
        ]);

        $this->postcards->create(
            $request->user(),
            [
                'kind' => Postcard::KIND_EXPERIENCE,
                'caption' => $request->input('caption'),
                'privacy' => 'public',
            ],
            [$request->file('media')]
        );

        return back()->with('success', 'Experience added successfully!');
    }

    public function destroy(Postcard $postcard)
    {
        if ((int) $postcard->user_id !== (int) auth()->id()) {
            abort(403);
        }

        $this->postcards->delete($postcard);

        return back()->with('success', 'Experience deleted successfully!');
    }

    public function view(Postcard $postcard, Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        if ($postcard->isExpired()) {
            return response()->json(['message' => 'Experience expired'], 410);
        }

        if ((int) $postcard->user_id === (int) $user->id) {
            return response()->json(['message' => 'Skipped self view'], 200);
        }

        PostcardView::updateOrCreate(
            ['postcard_id' => $postcard->id, 'user_id' => $user->id],
            ['viewed_at' => now()]
        );

        return response()->json(['message' => 'View recorded'], 200);
    }

    public function userExperiences(\App\Models\User $user)
    {
        $experiences = $user->activeExperiences()->with('media')->get()->map(function (Postcard $exp) {
            return [
                'id' => $exp->id,
                'media_url' => $exp->media_path ? asset('storage/'.ltrim($exp->media_path, '/')) : null,
                'media_type' => $exp->media_type,
                'caption' => $exp->caption,
            ];
        });

        return response()->json($experiences);
    }
}
