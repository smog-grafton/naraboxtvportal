<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class QueueRuntimeService
{
    public function workloads(): array
    {
        $default = (string) config('queue.default');
        $pairs = [
            [config('queue.priorities.connections.payments'), config('queue.priorities.payments')],
            [config('queue.priorities.connections.communications'), config('queue.priorities.communications')],
            [config('queue.priorities.connections.communications'), config('queue.priorities.campaigns')],
        ];
        foreach (['default', 'nbx-resync', 'contabo-imports', 'cdn-proxy', 'asset-migration'] as $queue) $pairs[] = [$default, $queue];
        // Retain visibility of pre-Redis work. Never silently abandon it.
        foreach (['default', 'critical-payments', 'communications', 'contabo-imports', 'cdn-proxy', 'nbx-resync', 'asset-migration'] as $queue) $pairs[] = ['database', $queue];

        return array_values(array_unique($pairs, SORT_REGULAR));
    }

    public function snapshot(string $connection, string $queue): array
    {
        $config = config('queue.connections.'.$connection, []);
        $row = ['connection' => $connection, 'queue' => $queue, 'ready' => 0, 'reserved' => 0, 'delayed' => 0, 'oldest_at' => null, 'oldest_sampled' => false];
        if (($config['driver'] ?? '') === 'database') {
            $query = DB::connection($config['connection'] ?? null)->table($config['table'] ?? 'jobs')->where('queue', $queue);
            $stats = $query->selectRaw('SUM(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN 1 ELSE 0 END) as ready, SUM(CASE WHEN reserved_at IS NOT NULL THEN 1 ELSE 0 END) as reserved, SUM(CASE WHEN reserved_at IS NULL AND available_at > ? THEN 1 ELSE 0 END) as `delayed`, MIN(created_at) as oldest', [time(), time()])->first();
            foreach (['ready', 'reserved', 'delayed'] as $key) $row[$key] = (int) $stats->$key;
            $row['oldest_at'] = $stats->oldest ? (int) $stats->oldest : null;
        } elseif (($config['driver'] ?? '') === 'redis') {
            $redis = Redis::connection($config['connection'] ?? 'default');
            $key = 'queues:'.$queue;
            $row['ready'] = (int) $redis->llen($key);
            $row['reserved'] = (int) $redis->zcard($key.':reserved');
            $row['delayed'] = (int) $redis->zcard($key.':delayed');
            $payloads = array_merge($redis->lrange($key, 0, 0), $redis->zrange($key.':reserved', 0, 99), $redis->zrange($key.':delayed', 0, 99));
            $times = array_filter(array_map(fn ($payload) => json_decode($payload, true)['queued_at'] ?? null, $payloads));
            $row['oldest_at'] = $times ? min($times) : null;
            $row['oldest_sampled'] = true;
        } else {
            $row['error'] = 'No persistent queue driver: '.($config['driver'] ?? 'unconfigured');
        }
        $prefix = 'runtime:queue:'.$connection.':'.$queue;
        $row['heartbeat'] = Cache::get($prefix.':heartbeat');
        $completed = 0;
        for ($minute = 0; $minute < 5; $minute++) $completed += (int) Cache::get($prefix.':processed:'.(intdiv(time(), 60) - $minute), 0);
        $row['processed_per_minute'] = $completed / 5;
        $row['failed_today'] = DB::connection(config('queue.failed.database'))
            ->table(config('queue.failed.table', 'failed_jobs'))
            ->where('connection', $connection)->where('queue', $queue)->whereDate('failed_at', today())->count();

        return $row;
    }

    public function heartbeat(string $connection, string $queues, string $phase = 'idle', int $timeout = 120): void
    {
        foreach (explode(',', $queues) as $queue) {
            Cache::put('runtime:queue:'.$connection.':'.$queue.':heartbeat', [
                'seen_at' => time(), 'phase' => $phase, 'pid' => getmypid(),
                'expires_at' => time() + ($phase === 'busy' ? $timeout + 60 : 90),
            ], max(300, $timeout + 60));
        }
    }

    public function processed(string $connection, string $queue): void
    {
        $key = 'runtime:queue:'.$connection.':'.$queue.':processed:'.intdiv(time(), 60);
        Cache::add($key, 0, 360);
        Cache::increment($key);
        $this->heartbeat($connection, $queue);
    }
}
