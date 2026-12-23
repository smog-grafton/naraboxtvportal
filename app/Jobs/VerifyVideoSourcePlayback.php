<?php

namespace App\Jobs;

use App\Models\VideoSource;
use App\Services\CdnPlaybackReadinessService;
use App\Services\MediaSourceHealthChecker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Normal verification path for a directly playable external URL, run after
 * the creating transaction commits so the save request never waits on the
 * media host. The source only becomes active (and downloadable/publishable)
 * once the existing health checker has verified it.
 */
class VerifyVideoSourcePlayback implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var array<int, int> */
    public array $backoff = [30, 120];

    public function __construct(
        public readonly int $videoSourceId,
        public readonly string $operationId,
    ) {}

    public function handle(CdnPlaybackReadinessService $readiness, MediaSourceHealthChecker $health): void
    {
        $source = VideoSource::query()->find($this->videoSourceId);
        if (! $source || data_get($source->metadata, 'verification.operation_id') !== $this->operationId
            || data_get($source->metadata, 'verification.status') === 'verified') {
            return;
        }

        try {
            if ($source->sourceable) {
                $readiness->syncForSourceable($source->sourceable, true, true);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }

        $result = $health->check($source->fresh());

        DB::transaction(function () use ($result): void {
            $locked = VideoSource::query()->lockForUpdate()->find($this->videoSourceId);
            if (! $locked || data_get($locked->metadata, 'verification.operation_id') !== $this->operationId) {
                return;
            }
            $metadata = (array) $locked->metadata;
            $metadata['verification'] = array_merge((array) ($metadata['verification'] ?? []), [
                'status' => $result['verified'] ? 'verified' : 'failed',
                'checked_at' => now()->toIso8601String(),
                'error' => $result['verified'] ? null : $result['error'],
            ]);
            $metadata['last_message'] = $result['verified']
                ? 'Playback URL verified.'
                : 'Playback URL could not be verified: '.($result['error'] ?? 'unknown error').' Edit the source to activate it manually.';

            $locked->update([
                'metadata' => $metadata,
                'is_active' => $result['verified'] ? (bool) ($metadata['requested_active'] ?? true) : $locked->is_active,
            ]);
        });
    }
}
