<?php

namespace App\Services\Search;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Qualified result selections only; never store a search query or a raw IP. */
class SearchInterestService
{
    public function available(): bool
    {
        return Cache::remember('search_interest:schema:v1', 30, fn (): bool => Schema::hasTable('search_interest_events'));
    }

    /** A short-lived proof that this entity appeared in a search response. */
    public function token(string $type, int $id): string
    {
        $expires = now()->addMinutes(15)->timestamp;
        $signature = hash_hmac('sha256', $type.'|'.$id.'|'.$expires, (string) config('app.key'));

        return $expires.'.'.$signature;
    }

    public function validToken(string $type, int $id, string $token): bool
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || ! ctype_digit($parts[0])) {
            return false;
        }
        $expires = (int) $parts[0];
        if ($expires < now()->timestamp || $expires > now()->addMinutes(15)->timestamp + 5) {
            return false;
        }
        $expected = hash_hmac('sha256', $type.'|'.$id.'|'.$expires, (string) config('app.key'));

        return hash_equals($expected, $parts[1]);
    }

    public function record(string $type, int $id, string $ip): void
    {
        $week = now()->startOfWeek()->toDateString();
        $viewer = hash_hmac('sha256', $week.'|'.$ip, (string) config('app.key'));
        DB::table('search_interest_events')->insertOrIgnore([
            'week_start' => $week,
            'entity_type' => $type,
            'entity_id' => $id,
            'viewer_hash' => $viewer,
            'created_at' => now(),
        ]);
    }

    /** @return array<int, array{entity_type: string, entity_id: int}> */
    public function popular(): array
    {
        $week = now()->startOfWeek()->toDateString();

        return Cache::remember('search_interest:week:'.$week, 300, function () use ($week): array {
            return DB::table('search_interest_events')
                ->select('entity_type', 'entity_id')
                ->selectRaw('COUNT(DISTINCT viewer_hash) AS viewers')
                ->where('week_start', $week)
                ->groupBy('entity_type', 'entity_id')
                ->havingRaw('COUNT(DISTINCT viewer_hash) >= 3')
                ->orderByDesc('viewers')
                ->orderBy('entity_type')->orderBy('entity_id')
                ->limit(24)
                ->get()
                ->map(fn ($row): array => ['entity_type' => $row->entity_type, 'entity_id' => (int) $row->entity_id])
                ->all();
        });
    }
}
