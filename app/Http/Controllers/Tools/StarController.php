<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Models\Tools\Star;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StarController extends Controller
{
    /**
     * Store a vote, one per IP address (enforced by a unique index).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vote' => ['required', 'integer', 'between:1,5'],
        ]);

        $star = Star::createOrFirst(
            ['ip_address' => $request->ip()],
            ['vote' => (int) $validated['vote']],
        );

        if (! $star->wasRecentlyCreated) {
            return response()->json(['message' => 'You already voted'], 403);
        }

        return response()->json(['message' => 'Thank you for the feedback!']);
    }

    /**
     * Get the average value.
     */
    public function averageStar(): JsonResponse
    {
        return response()->json([
            'count' => Star::count(),
            'average' => number_format((float) Star::avg('vote'), 2),
        ]);
    }
}
