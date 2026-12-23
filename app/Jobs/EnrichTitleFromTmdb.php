<?php

namespace App\Jobs;

use App\Models\ContentEnrichment;
use App\Services\ContentCreation\TitleEnrichmentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Background TMDB enrichment for a newly created (or manually retried)
 * title. Runs on the default queue with bounded retries; status is kept on
 * the content_enrichments row so staff can see and retry it.
 */
class EnrichTitleFromTmdb implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(public readonly int $enrichmentId) {}

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('title-enrichment:'.$this->enrichmentId))->releaseAfter(60)->expireAfter(600)];
    }

    public function handle(TitleEnrichmentService $service): void
    {
        $enrichment = ContentEnrichment::query()->find($this->enrichmentId);
        if ($enrichment === null || $enrichment->status === ContentEnrichment::STATUS_COMPLETED) {
            return;
        }

        $enrichment->forceFill([
            'status' => ContentEnrichment::STATUS_RUNNING,
            'attempts' => (int) $enrichment->attempts + 1,
            'started_at' => now(),
        ])->save();

        try {
            $summary = $service->run($enrichment);
        } catch (\Throwable $exception) {
            $enrichment->forceFill([
                'status' => $this->attempts() >= $this->tries ? ContentEnrichment::STATUS_FAILED : ContentEnrichment::STATUS_PENDING,
                'last_error' => TitleEnrichmentService::safeError($exception),
            ])->save();

            throw $exception;
        }

        $enrichment->forceFill([
            'status' => ContentEnrichment::STATUS_COMPLETED,
            'summary' => $summary,
            'last_error' => null,
            'completed_at' => now(),
        ])->save();
    }

    public function failed(?\Throwable $exception): void
    {
        ContentEnrichment::query()->whereKey($this->enrichmentId)
            ->where('status', '!=', ContentEnrichment::STATUS_COMPLETED)
            ->update([
                'status' => ContentEnrichment::STATUS_FAILED,
                'last_error' => $exception ? TitleEnrichmentService::safeError($exception) : 'TMDB enrichment failed.',
                'updated_at' => now(),
            ]);

        Log::warning('TMDB enrichment failed', ['enrichment_id' => $this->enrichmentId]);
    }
}
