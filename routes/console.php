<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule subscription expiration check to run every hour
Schedule::command('runtime:heartbeat')->everyMinute()->withoutOverlapping();
Schedule::command('subscriptions:expire')->everyMinute()->withoutOverlapping();

// Reconcile pending ioTec Pay transactions every 10 minutes
Schedule::command('iotec:reconcile-pending --limit=250')
    ->name('iotec:reconcile-pending')
    ->withoutOverlapping()
    ->everyMinute();

// Reconcile pending PawaPay deposits every 5 minutes
Schedule::command('pawapay:reconcile-pending --limit=250')
    ->name('pawapay:reconcile-pending')
    ->withoutOverlapping()
    ->everyFiveMinutes();

// Mark creator earnings available (after hold period) daily
Schedule::command('creator:mark-earnings-available')->daily();
Schedule::command('partner:mark-earnings-available')->daily();
Schedule::command('partner:apply-inactivity-rule')->daily()->withoutOverlapping();
Schedule::command('creator:reconcile-withdrawals --limit=100')
    ->name('creator:reconcile-withdrawals')
    ->withoutOverlapping()
    ->everyFiveMinutes();
Schedule::command('creator:cleanup-evidence --limit=500')
    ->name('creator:cleanup-evidence')
    ->withoutOverlapping()
    ->dailyAt('02:30');

Schedule::command('operations:expire')
    ->name('operations:expire')
    ->withoutOverlapping()
    ->everyMinute();

Artisan::command('cdn:sync-playback-readiness {--limit=300 : Maximum CDN-backed sourceables to inspect} {--queue-missing : Ask CDN to queue optimization when HLS is missing} {--force : Ignore readiness check TTL}', function () {
    $limit = max(1, (int) $this->option('limit'));
    $queueMissing = (bool) $this->option('queue-missing');
    $force = (bool) $this->option('force');
    $service = app(\App\Services\CdnPlaybackReadinessService::class);

    $rows = \App\Models\VideoSource::query()
        ->whereNotNull('metadata->cdn_source_id')
        ->latest('id')
        ->limit($limit * 4)
        ->get(['id', 'sourceable_type', 'sourceable_id'])
        ->unique(fn (\App\Models\VideoSource $source): string => $source->sourceable_type.':'.$source->sourceable_id)
        ->take($limit);

    $checked = 0;
    $queued = 0;
    $sourceables = 0;

    foreach ($rows as $row) {
        $modelClass = (string) $row->sourceable_type;
        if (! class_exists($modelClass)) {
            continue;
        }

        $sourceable = $modelClass::find($row->sourceable_id);
        if (! $sourceable) {
            continue;
        }

        $result = $service->syncForSourceable($sourceable, $queueMissing, $force);
        $checked += (int) ($result['checked'] ?? 0);
        $queued += (int) ($result['queued'] ?? 0);
        $sourceables++;
    }

    $this->info("Checked {$checked} CDN URL(s) across {$sourceables} sourceable record(s); queued {$queued} CDN optimization request(s).");
})->purpose('Verify CDN HLS/MP4 readiness and promote ready HLS sources to primary playback');

// CDN, Bunny, NBX and Telescope sync run under independent production timers.

if ((bool) config('services.nbx_engine.scheduled_backfill_enabled', false)) {
    $limit = max(1, (int) config('services.nbx_engine.scheduled_backfill_limit', 10));
    Schedule::command('nbx:backfill-contabo-sources --limit='.$limit)
        ->name('nbx:backfill-contabo-sources')
        ->withoutOverlapping()
        ->hourly();
}


// Keep queue processing alive on hosts without systemd/Supervisor. A VPS
// should set QUEUE_SCHEDULED_FALLBACK_ENABLED=false and run the persistent
// workers documented in docs/vps-runtime-operations.md instead.
if ((bool) config('queue.managed_workers.scheduled_fallback_enabled', false)) {
    // Payment checks are customer-facing and must not queue behind the default
    // workload on installations that still rely on the scheduler fallback.
    Schedule::command('queue:work database-payments --queue=critical-payments --timeout=120 --tries=5 --sleep=1 --stop-when-empty')
        ->name('queue:work:critical-payments')
        ->withoutOverlapping(10)
        ->runInBackground()
        ->everyMinute();

    Schedule::command('queue:work database --queue=contabo-imports --timeout=21600 --tries=1 --sleep=3 --stop-when-empty')
        ->name('queue:work:contabo-imports')
        ->withoutOverlapping(480)
        ->runInBackground()
        ->everyMinute();

    Schedule::command('queue:work database --queue=default --timeout=3600 --tries=3 --sleep=3 --stop-when-empty')
        ->name('queue:work:default')
        ->withoutOverlapping(90)
        ->runInBackground()
        ->everyMinute();

    // Keep communication and resync work clear of long-running import jobs.
    Schedule::command('queue:work database-communications --queue=communications --timeout=120 --tries=3 --sleep=3 --stop-when-empty')
        ->name('queue:work:communications')
        ->withoutOverlapping(10)
        ->runInBackground()
        ->everyMinute();

    Schedule::command('queue:work database --queue=nbx-resync --timeout=300 --tries=2 --sleep=3 --stop-when-empty')
        ->name('queue:work:nbx-resync')
        ->withoutOverlapping(15)
        ->runInBackground()
        ->everyMinute();

    // CDN proxy jobs can legitimately stream a source for up to two hours.
    Schedule::command('queue:work database --queue=cdn-proxy --timeout=7200 --tries=2 --sleep=3 --stop-when-empty')
        ->name('queue:work:cdn-proxy')
        ->withoutOverlapping(480)
        ->runInBackground()
        ->everyMinute();
}

// Persistent workers only need an explicit restart at deployment time. Keep
// the old periodic restart for scheduler-driven fallback workers only.
if ((bool) config('queue.managed_workers.scheduled_restart_enabled', false)) {
    Schedule::command('queue:restart')
        ->name('queue:restart:scheduled')
        ->everyFifteenMinutes();
}

Schedule::command('devices:cleanup')->everyFiveMinutes()->withoutOverlapping();

// Retain only the current and preceding two weekly search-interest windows.
Artisan::command('search-interest:prune', function () {
    if (! \Illuminate\Support\Facades\Schema::hasTable('search_interest_events')) return;
    \Illuminate\Support\Facades\DB::table('search_interest_events')->where('week_start', '<', now()->startOfWeek()->subWeeks(2)->toDateString())->delete();
})->purpose('Remove expired anonymous search interest');
Schedule::command('search-interest:prune')->daily()->withoutOverlapping();
