<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ManagedStorageTarget;
use Illuminate\Http\JsonResponse;

/**
 * Private worker-only configuration handoff for targets created in Filament.
 * Teletyde needs short-lived in-memory S3 credentials to upload Telescope
 * jobs, so this endpoint is protected by the worker bearer-token middleware
 * and is never part of the public API surface.
 */
class WorkerStorageTargetController extends Controller
{
    public function index(): JsonResponse
    {
        return response()
            ->json([
                'targets' => ManagedStorageTarget::query()
                    ->where('enabled', true)
                    ->where('writable', true)
                    ->orderByDesc('priority')
                    ->orderBy('key')
                    ->get()
                    ->map(fn (ManagedStorageTarget $target): array => $target->teletydeConfig())
                    ->values()
                    ->all(),
            ])
            ->header('Cache-Control', 'no-store');
    }

    public function show(string $key): JsonResponse
    {
        $target = ManagedStorageTarget::query()->where('key', $key)->firstOrFail();

        if (! $target->enabled || ! $target->writable) {
            abort(409, 'The requested storage target is disabled or read-only.');
        }

        return response()
            ->json(['target' => $target->teletydeConfig()])
            ->header('Cache-Control', 'no-store');
    }
}
