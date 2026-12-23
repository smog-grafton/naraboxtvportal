<?php

namespace App\Console\Commands;

use App\Services\QueueRuntimeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class QueueRuntime extends Command
{
    protected $signature = 'queue:runtime {--json}';
    protected $description = 'Report Redis and database queue state and observed worker/scheduler heartbeats';

    public function handle(QueueRuntimeService $runtime): int
    {
        $rows = [];
        foreach ($runtime->workloads() as [$connection, $queue]) {
            try {
                $rows[] = $runtime->snapshot($connection, $queue);
            } catch (\Throwable $error) {
                $rows[] = compact('connection', 'queue') + ['error' => $error->getMessage()];
            }
        }
        $this->line(json_encode(['scheduler_last_seen' => Cache::get('runtime:scheduler'), 'queues' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return collect($rows)->contains(fn ($row) => isset($row['error'])) ? self::FAILURE : self::SUCCESS;
    }
}
