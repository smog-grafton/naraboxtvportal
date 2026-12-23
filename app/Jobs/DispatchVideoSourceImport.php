<?php

namespace App\Jobs;

use App\Services\TelescopeImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * Sends one reserved Telescope source to Teletyde after the creating
 * transaction commits. Safe to run more than once: the source row is the
 * idempotency record (operation ID + dispatch status) and Teletyde returns
 * the existing job for a repeated create of the same portal source.
 */
class DispatchVideoSourceImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 90;

    public function __construct(
        public readonly int $videoSourceId,
        public readonly string $operationId,
    ) {}

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [15, 60, 180, 600];
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('video-source-dispatch:'.$this->videoSourceId))->releaseAfter(30)->expireAfter(180)];
    }

    public function handle(TelescopeImportService $telescope): void
    {
        $result = $telescope->dispatchReserved($this->videoSourceId, $this->operationId);

        if ($result['outcome'] === 'rejected') {
            // Teletyde answered and refused (validation, auth, disabled
            // target). Retrying the same request would not help.
            $telescope->markDispatchFailed($this->videoSourceId, $this->operationId, (string) ($result['error'] ?? 'Teletyde rejected the import.'));

            return;
        }

        if ($result['outcome'] === 'transient') {
            if ($this->attempts() >= $this->tries) {
                $telescope->markDispatchFailed($this->videoSourceId, $this->operationId, (string) ($result['error'] ?? 'Teletyde was unavailable.'));

                return;
            }

            $this->release($this->backoff()[min($this->attempts() - 1, count($this->backoff()) - 1)]);
        }
    }

    public function failed(\Throwable $exception): void
    {
        app(TelescopeImportService::class)->markDispatchFailed(
            $this->videoSourceId,
            $this->operationId,
            'Submission to Teletyde failed: '.$exception->getMessage(),
        );
    }
}
