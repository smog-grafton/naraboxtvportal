<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

class DiagnoseQueue extends Command
{
    protected $signature = 'queue:diagnose
        {--connection=database : Laravel database or Redis queue connection to inspect}
        {--queue=* : Limit the report to one or more queue names}
        {--inspect=25000 : Maximum queued payloads to classify by job class (0 means all)}';

    protected $description = 'Report queue age, reservation state, producers and job classes without exposing payload data';

    public function handle(): int
    {
        $connectionName = (string) $this->option('connection');
        $queueConfig = config("queue.connections.{$connectionName}");

        if (($queueConfig['driver'] ?? null) === 'redis') {
            return $this->redisReport($connectionName);
        }

        if (! is_array($queueConfig) || ($queueConfig['driver'] ?? null) !== 'database') {
            $this->error("Queue connection [{$connectionName}] is not a configured database queue.");

            return self::FAILURE;
        }

        $databaseConnection = $queueConfig['connection'] ?: config('database.default');
        $table = (string) ($queueConfig['table'] ?? 'jobs');
        /** @var ConnectionInterface $database */
        $database = DB::connection($databaseConnection);

        if (! $database->getSchemaBuilder()->hasTable($table)) {
            $this->error("Queue table [{$table}] does not exist on database connection [{$databaseConnection}].");

            return self::FAILURE;
        }

        $queues = array_values(array_filter(array_map(
            fn (mixed $queue): string => trim((string) $queue),
            (array) $this->option('queue'),
        )));

        $summaryQuery = $database->table($table);
        if ($queues !== []) {
            $summaryQuery->whereIn('queue', $queues);
        }

        $summary = $summaryQuery
            ->selectRaw('queue, COUNT(*) as jobs, SUM(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN 1 ELSE 0 END) as ready_jobs, SUM(CASE WHEN reserved_at IS NULL AND available_at > ? THEN 1 ELSE 0 END) as delayed_jobs, SUM(CASE WHEN reserved_at IS NOT NULL THEN 1 ELSE 0 END) as reserved_jobs, MIN(created_at) as oldest_created_at, MAX(created_at) as newest_created_at', [time(), time()])
            ->groupBy('queue')
            ->orderByDesc('jobs')
            ->get();

        if ($summary->isEmpty()) {
            $this->info('No matching database queue jobs were found.');

            return self::SUCCESS;
        }

        $this->info("Database queue diagnostic: {$connectionName} ({$databaseConnection}.{$table})");
        $this->table(
            ['Queue', 'Jobs', 'Ready', 'Reserved', 'Delayed', 'Oldest job', 'Oldest age', 'Newest job'],
            $summary->map(fn (object $row): array => [
                $row->queue,
                number_format((int) $row->jobs),
                number_format((int) $row->ready_jobs),
                number_format((int) $row->reserved_jobs),
                number_format((int) $row->delayed_jobs),
                $this->timestampLabel($row->oldest_created_at),
                $this->ageLabel($row->oldest_created_at),
                $this->timestampLabel($row->newest_created_at),
            ])->all(),
        );

        $inspect = max(0, (int) $this->option('inspect'));
        $classCounts = [];
        $inspected = 0;
        $payloadQuery = $database->table($table)->select(['id', 'queue', 'payload']);
        if ($queues !== []) {
            $payloadQuery->whereIn('queue', $queues);
        }

        $payloadQuery->orderBy('id')->chunkById(500, function ($jobs) use (&$classCounts, &$inspected, $inspect): bool {
            foreach ($jobs as $job) {
                if ($inspect !== 0 && $inspected >= $inspect) {
                    return false;
                }

                $class = $this->jobClass((string) $job->payload);
                $decoded = json_decode($job->payload, true);
                $key = $job->queue.' | '.$class.' | '.($decoded['producer'] ?? 'legacy producer not recorded');
                $classCounts[$key] = ($classCounts[$key] ?? 0) + 1;
                $inspected++;
            }

            return true;
        });

        arsort($classCounts);
        $this->newLine();
        $this->info('Job classes inspected: '.number_format($inspected).($inspect !== 0 && $inspected >= $inspect ? " (capped at {$inspect})" : ''));
        $this->table(
            ['Queue | Job class', 'Jobs'],
            collect($classCounts)->map(fn (int $count, string $class): array => [$class, number_format($count)])->take(40)->values()->all(),
        );

        $failedTable = (string) config('queue.failed.table', 'failed_jobs');
        if ($database->getSchemaBuilder()->hasTable($failedTable)) {
            $failedToday = $database->table($failedTable)->whereDate('failed_at', today())->count();
            $this->newLine();
            $this->line('Failed jobs today: '.number_format($failedToday).'. Inspect with: php artisan queue:failed');
        }

        return self::SUCCESS;
    }

    private function redisReport(string $connection): int
    {
        $runtime = app(\App\Services\QueueRuntimeService::class);
        $queues = (array) $this->option('queue');
        if ($queues === []) {
            $queues = array_values(array_unique(array_map(fn ($pair) => $pair[1], array_filter($runtime->workloads(), fn ($pair) => $pair[0] === $connection))));
        }
        $redis = \Illuminate\Support\Facades\Redis::connection(config('queue.connections.'.$connection.'.connection', 'default'));
        $counts = [];
        $inspected = 0;
        $cap = max(0, (int) $this->option('inspect'));
        foreach ($queues as $queue) {
            $this->line(json_encode($runtime->snapshot($connection, $queue), JSON_UNESCAPED_SLASHES));
            foreach (['' => 'ready', ':reserved' => 'reserved', ':delayed' => 'delayed'] as $suffix => $state) {
                for ($offset = 0; ; $offset += 500) {
                    $payloads = $suffix === '' ? $redis->lrange('queues:'.$queue, $offset, $offset + 499) : $redis->zrange('queues:'.$queue.$suffix, $offset, $offset + 499);
                    foreach ($payloads as $payload) {
                        if ($cap && $inspected >= $cap) break 3;
                        $decoded = json_decode($payload, true);
                        $key = $queue.' | '.$state.' | '.$this->jobClass($payload).' | '.($decoded['producer'] ?? 'legacy producer not recorded');
                        $counts[$key] = ($counts[$key] ?? 0) + 1;
                        $inspected++;
                    }
                    if (count($payloads) < 500) break;
                }
            }
        }
        arsort($counts);
        $this->info('Payloads inspected: '.$inspected);
        $this->table(['Queue | State | Class | Producer', 'Count'], collect($counts)->map(fn ($count, $key) => [$key, $count])->values()->all());

        return self::SUCCESS;
    }

    private function jobClass(string $payload): string
    {
        $decoded = json_decode($payload, true);
        if (! is_array($decoded)) {
            return 'Unreadable payload';
        }

        $class = $decoded['displayName']
            ?? data_get($decoded, 'data.commandName')
            ?? data_get($decoded, 'data.job')
            ?? 'Unknown job class';

        return is_string($class) && $class !== '' ? $class : 'Unknown job class';
    }

    private function timestampLabel(mixed $timestamp): string
    {
        return is_numeric($timestamp)
            ? Carbon::createFromTimestamp((int) $timestamp)->toDateTimeString()
            : 'unknown';
    }

    private function ageLabel(mixed $timestamp): string
    {
        return is_numeric($timestamp)
            ? Carbon::createFromTimestamp((int) $timestamp)->diffForHumans(now(), true)
            : 'unknown';
    }
}
