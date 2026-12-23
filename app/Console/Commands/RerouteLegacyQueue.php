<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RerouteLegacyQueue extends Command
{
    protected $signature = 'queue:reroute-legacy {--class= : Exact reviewed job class} {--limit=500} {--apply : Move reviewed unreserved rows; otherwise report only}';
    protected $description = 'Move a reviewed job class out of database/default without deleting or executing jobs';

    public function handle(): int
    {
        $routes = [
            \App\Jobs\MigrateLaravelAsset::class => 'asset-migration',
            \App\Jobs\ReconcilePaymentTransaction::class => 'critical-payments',
            \App\Jobs\ReconcilePawaPayTransaction::class => 'critical-payments',
            \App\Jobs\SendTemplatedEmailJob::class => 'communications',
            \App\Jobs\SendAdminAlertJob::class => 'communications',
            \App\Listeners\SendPaymentCommunications::class => 'communications',
            \App\Listeners\SendWelcomeCommunication::class => 'communications',
            \App\Jobs\SendCampaignJob::class => 'campaigns',
            \App\Jobs\FetchVideoFromUrlJob::class => 'contabo-imports',
            \App\Jobs\TelegramToContaboImportJob::class => 'contabo-imports',
            \App\Jobs\CdnFetchAndPushJob::class => 'cdn-proxy',
            \App\Jobs\RecreateNbxSourceJob::class => 'nbx-resync',
            \App\Jobs\RediscoverNbxSourceJob::class => 'nbx-resync',
        ];
        $class = (string) $this->option('class');
        if (! isset($routes[$class])) {
            $this->error('Select one reviewed class from queue:diagnose. Unknown classes are never replayed.');
            $this->line(implode(PHP_EOL, array_keys($routes)));

            return self::FAILURE;
        }
        $database = DB::connection(config('queue.connections.database.connection'));
        $table = config('queue.connections.database.table', 'jobs');
        $limit = max(1, min(5000, (int) $this->option('limit')));
        $count = 0;
        $database->table($table)->where('queue', 'default')->whereNull('reserved_at')->orderBy('id')
            ->chunkById(500, function ($jobs) use ($database, $table, $class, $routes, $limit, &$count): bool {
                foreach ($jobs as $job) {
                    $payload = json_decode($job->payload, true);
                    if (($payload['displayName'] ?? data_get($payload, 'data.commandName')) !== $class) continue;
                    if ($this->option('apply')) {
                        $count += $database->table($table)->where('id', $job->id)->where('queue', 'default')->whereNull('reserved_at')->update(['queue' => $routes[$class]]);
                    } else {
                        $count++;
                    }
                    if ($count >= $limit) return false;
                }

                return true;
            });
        $this->info(($this->option('apply') ? 'Moved ' : 'Would move ').$count.' unreserved rows to database/'.$routes[$class].'. No jobs executed or deleted.');

        return self::SUCCESS;
    }
}
