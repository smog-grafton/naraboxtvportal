<?php

namespace App\Providers;

use App\Services\QueueRuntimeService;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class QueueRuntimeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Queue::createPayloadUsing(function ($connection, $queue, $payload): array {
            $producer = null;
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 30) as $frame) {
                $file = $frame['file'] ?? '';
                if (str_starts_with($file, app_path().DIRECTORY_SEPARATOR) && $file !== __FILE__) {
                    $producer = substr($file, strlen(base_path()) + 1).':'.($frame['line'] ?? 0);
                    break;
                }
            }

            return ['queued_at' => time(), 'producer' => $producer];
        });
        Queue::looping(fn (Looping $event) => app(QueueRuntimeService::class)->heartbeat($event->connectionName, $event->queue ?? 'default'));
        Queue::before(fn (JobProcessing $event) => app(QueueRuntimeService::class)->heartbeat($event->connectionName, $event->job->getQueue(), 'busy', $event->job->timeout() ?? 120));
        Queue::after(fn (JobProcessed $event) => app(QueueRuntimeService::class)->processed($event->connectionName, $event->job->getQueue()));
    }
}
