<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PlaybackLeaseService;
use Illuminate\Http\Request;

class PlaybackLeaseController extends Controller
{
    public function update(Request $request, string $id, PlaybackLeaseService $leases)
    {
        $data = $request->validate(['ended' => 'sometimes|boolean']);
        $leases->heartbeat($request, $request->user(), $id, (bool) ($data['ended'] ?? false));

        return response()->json(['message' => 'Playback updated.']);
    }
}
