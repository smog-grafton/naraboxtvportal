<?php

namespace App\Services;

use App\Models\CreatorContentSubmission;
use App\Models\VideoSource;
use App\Services\Media\TelegramProcessingProfile;
use App\Services\Storage\StorageTargetRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TelescopeImportService
{
    public function __construct(
        private readonly TelebotClientService $telebot,
        private readonly CreatorContentWorkflowService $workflow,
    ) {}

    public const DISPATCH_PENDING = 'pending';

    public const DISPATCH_DISPATCHING = 'dispatching';

    public const DISPATCH_RETRYING = 'retrying';

    public const DISPATCH_DISPATCHED = 'dispatched';

    public const DISPATCH_FAILED = 'failed';

    /**
     * Submit synchronously (reserve + dispatch in the caller's request).
     * Kept for existing callers such as the Creator API.
     */
    public function submit(Model $sourceable, array $data, string $assetType): VideoSource
    {
        $source = $this->reserveTelegram($sourceable, $data, $assetType);

        return $this->dispatchOrFail($source);
    }

    /**
     * Register a public HTTP(S) source for Teletyde. This deliberately shares
     * the callback/status mechanism with Telescope Telegram jobs, but the
     * worker chooses a separate acquisition path and never contacts Telegram.
     */
    public function submitRemoteUrl(Model $sourceable, array $data, string $assetType): VideoSource
    {
        $source = $this->reserveRemoteUrl($sourceable, $data, $assetType);

        return $this->dispatchOrFail($source);
    }

    /**
     * Create the one pending Telescope source row for a Telegram message link
     * without contacting Teletyde. The caller decides when to dispatch, so a
     * title, its relationships and this row can commit together first.
     */
    public function reserveTelegram(Model $sourceable, array $data, string $assetType): VideoSource
    {
        $telegramUrl = \App\Support\Media\TelegramMessageLink::normalize((string) ($data['url'] ?? '')) ?? '';
        if (! preg_match('~^(?:https?://(?:www\.)?(?:t\.me|telegram\.me|telegram\.dog)/|tg:)~i', $telegramUrl)) {
            throw new \RuntimeException('Please enter a valid Telegram message URL for Telescope.');
        }

        return $this->reserve($sourceable, $data, $assetType, 'telescope', [
            'telegram_url' => $telegramUrl,
            'last_message' => 'Waiting to send the import request to Teletyde.',
        ], (array) ($data['processing'] ?? []));
    }

    public function reserveRemoteUrl(Model $sourceable, array $data, string $assetType): VideoSource
    {
        $remoteUrl = trim((string) ($data['url'] ?? ''));
        $scheme = strtolower((string) parse_url($remoteUrl, PHP_URL_SCHEME));
        if (! filter_var($remoteUrl, FILTER_VALIDATE_URL) || ! in_array($scheme, ['http', 'https'], true)) {
            throw new \RuntimeException('Please enter a valid public HTTP or HTTPS video URL for the Remote URL — Telebot Import.');
        }

        return $this->reserve($sourceable, $data, $assetType, 'telescope_remote_url', [
            'telescope_source_kind' => 'remote_url',
            'remote_url' => $remoteUrl,
            'last_message' => 'Waiting to send the remote URL import request to Teletyde.',
        ], (array) ($data['processing'] ?? ['mode' => 'direct_transfer']));
    }

    /**
     * Send a reserved source to Teletyde once.
     *
     * Teletyde derives its job ID from the portal source ID and returns the
     * existing job for a repeated create, so a retried dispatch can never
     * start a second import. After an ambiguous attempt (timeout, 5xx, or a
     * worker that died mid-request) the expected job is looked up first and
     * adopted if Teletyde already has it.
     *
     * @return array{outcome: 'dispatched'|'skipped'|'rejected'|'transient', source: ?VideoSource, error?: string}
     */
    public function dispatchReserved(int $sourceId, string $operationId): array
    {
        $claim = DB::transaction(function () use ($sourceId, $operationId): ?array {
            $source = VideoSource::query()->lockForUpdate()->find($sourceId);
            if (! $source || ! in_array($source->type, ['telescope', 'telescope_remote_url'], true)) {
                return null;
            }
            $metadata = (array) $source->metadata;
            $dispatch = (array) ($metadata['dispatch'] ?? []);
            $status = (string) ($dispatch['status'] ?? self::DISPATCH_PENDING);
            if (($dispatch['operation_id'] ?? null) !== $operationId
                || ! in_array($status, [self::DISPATCH_PENDING, self::DISPATCH_DISPATCHING, self::DISPATCH_RETRYING], true)) {
                return null;
            }

            // An "accepted" callback may already have told us the job ID.
            $knownJobId = (string) ($source->processing_job_id ?: ($metadata['telescope_job_id'] ?? ''));
            if ($knownJobId !== '') {
                $this->markDispatched($source, $knownJobId);

                return null;
            }

            $dispatch['status'] = self::DISPATCH_DISPATCHING;
            $dispatch['attempts'] = (int) ($dispatch['attempts'] ?? 0) + 1;
            $dispatch['last_attempt_at'] = now()->toIso8601String();
            $metadata['dispatch'] = $dispatch;
            $source->update(['metadata' => $metadata]);

            return ['source' => $source->fresh(), 'ambiguous' => $status !== self::DISPATCH_PENDING];
        });

        if ($claim === null) {
            return ['outcome' => 'skipped', 'source' => VideoSource::query()->find($sourceId)];
        }

        /** @var VideoSource $source */
        $source = $claim['source'];
        if ($claim['ambiguous']) {
            $existing = $this->telebot->telescopeJobStatus(self::expectedJobId($source));
            if (($existing['ok'] ?? false) && (string) data_get($existing, 'data.job_id', '') !== '') {
                return ['outcome' => 'dispatched', 'source' => $this->applyDispatchResult($source->id, $operationId, [
                    'ok' => true,
                    'job_id' => (string) data_get($existing, 'data.job_id'),
                    'data' => $existing['data'],
                ])];
            }
        }

        $metadata = (array) $source->metadata;
        $owner = $source->sourceable;
        $jobMetadata = array_merge((array) ($metadata['caller_metadata'] ?? []), [
            'asset_type' => (string) ($metadata['asset_type'] ?? 'movie'),
            'sourceable_type' => $source->sourceable_type,
            'sourceable_id' => $source->sourceable_id,
            'title' => (string) ($owner->title ?? ''),
        ]);
        $storageTarget = (string) ($metadata['requested_storage_target'] ?? ($source->storage_target_key ?: 'auto'));
        $processing = (array) ($metadata['processing'] ?? []);

        $result = $source->type === 'telescope_remote_url'
            ? $this->telebot->createRemoteUrlTelescopeJob((string) ($metadata['remote_url'] ?? ''), $source->id, $storageTarget, $jobMetadata, $processing)
            : $this->telebot->createTelescopeJob((string) ($metadata['telegram_url'] ?? ''), $source->id, $storageTarget, $jobMetadata, $processing);

        $updated = $this->applyDispatchResult($source->id, $operationId, $result);
        if ($result['ok'] ?? false) {
            return ['outcome' => 'dispatched', 'source' => $updated];
        }

        $statusCode = $result['status_code'] ?? null;
        $transient = $statusCode === null || $statusCode >= 500 || $statusCode === 429 || $statusCode === 408;

        return [
            'outcome' => $transient ? 'transient' : 'rejected',
            'source' => $updated,
            'error' => (string) ($result['error'] ?? 'Teletyde did not accept the Telescope import.'),
        ];
    }

    /** Teletyde's deterministic job ID for a portal source (uuid5, URL namespace). */
    public static function expectedJobId(VideoSource $source): string
    {
        $name = $source->type === 'telescope_remote_url'
            ? 'teletyde:telescope:remote-url:portal:'.$source->id
            : 'teletyde:telescope:portal:'.$source->id;

        return \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, $name)->toString();
    }

    /**
     * Mark a dispatch that ran out of automatic retries (or was rejected)
     * as failed on the same source, leaving a retry action available.
     */
    public function markDispatchFailed(int $sourceId, string $operationId, string $error): ?VideoSource
    {
        return DB::transaction(function () use ($sourceId, $operationId, $error): ?VideoSource {
            $source = VideoSource::query()->lockForUpdate()->find($sourceId);
            if (! $source || data_get($source->metadata, 'dispatch.operation_id') !== $operationId
                || $source->processing_job_id || data_get($source->metadata, 'telescope_job_id')) {
                return $source;
            }
            $metadata = (array) $source->metadata;
            $metadata['dispatch'] = array_merge((array) ($metadata['dispatch'] ?? []), [
                'status' => self::DISPATCH_FAILED,
                'failed_at' => now()->toIso8601String(),
                'error' => self::safeError($error),
            ]);
            $metadata['telescope_status'] = 'failed';
            $metadata['last_error'] = self::safeError($error);
            $metadata['last_message'] = 'Could not send the import to Teletyde. Use “Retry submission” once Teletyde is available.';
            $source->update(['metadata' => $metadata, 'is_active' => false]);

            return $source->fresh();
        });
    }

    /**
     * Re-queue the submission of a source Teletyde never accepted. Uses a
     * new operation ID on the same source; nothing is sent synchronously.
     */
    public function requeueDispatch(VideoSource $source): string
    {
        return DB::transaction(function () use ($source): string {
            $locked = VideoSource::query()->lockForUpdate()->findOrFail($source->id);
            $metadata = (array) $locked->metadata;
            if ($locked->processing_job_id || ($metadata['telescope_job_id'] ?? null)
                || data_get($metadata, 'dispatch.status') !== self::DISPATCH_FAILED) {
                throw new \RuntimeException('Only a submission Teletyde never accepted can be re-sent. Use Retry Telescope for a failed import.');
            }
            $operationId = (string) \Illuminate\Support\Str::uuid();
            $metadata['dispatch'] = array_merge((array) ($metadata['dispatch'] ?? []), [
                'status' => self::DISPATCH_PENDING,
                'operation_id' => $operationId,
                'queued_at' => now()->toIso8601String(),
                'error' => null,
            ]);
            $metadata['telescope_status'] = 'submitting';
            $metadata['last_error'] = null;
            $metadata['last_message'] = 'Waiting to send the import request to Teletyde.';
            $locked->update(['metadata' => $metadata]);
            \App\Jobs\DispatchVideoSourceImport::dispatch($locked->id, $operationId)->afterCommit();

            return $operationId;
        });
    }

    private function reserve(Model $sourceable, array $data, string $assetType, string $type, array $typeMetadata, array $processingInput): VideoSource
    {
        $storageTarget = trim((string) ($data['nbx_storage_target'] ?? 'auto')) ?: 'auto';
        if (! array_key_exists($storageTarget, app(StorageTargetRegistry::class)->selectOptions())) {
            throw ValidationException::withMessages(['nbx_storage_target' => 'Select a configured storage destination.']);
        }
        $processing = TelegramProcessingProfile::normalize($processingInput);
        // This is server-provided context only. It lets callback/reconciliation
        // update the correct creator submission without trusting browser data.
        $callerMetadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $operationId = (string) ($data['operation_id'] ?? \Illuminate\Support\Str::uuid());

        return $sourceable->videoSources()->create([
            'type' => $type,
            'url' => null,
            'file_path' => null,
            'quality' => (string) ($data['quality'] ?? 'auto'),
            'format' => (string) ($data['format'] ?? 'auto'),
            'file_size' => null,
            'duration_seconds' => null,
            'is_primary' => false,
            'is_active' => false,
            'storage_target_key' => $storageTarget === 'auto' ? null : $storageTarget,
            'metadata' => array_merge($callerMetadata, $typeMetadata, [
                'provider' => 'telescope',
                'telescope_status' => 'submitting',
                'telescope_progress' => 0,
                'requested_active' => (bool) ($data['is_active'] ?? true),
                'requested_primary' => (bool) ($data['is_primary'] ?? false),
                'requested_storage_target' => $storageTarget,
                'processing' => $processing,
                'processing_contract_version' => 1,
                'asset_type' => $assetType,
                'caller_metadata' => $callerMetadata,
                'dispatch' => [
                    'status' => self::DISPATCH_PENDING,
                    'operation_id' => $operationId,
                    'attempts' => 0,
                    'queued_at' => now()->toIso8601String(),
                ],
                'attempt_log' => [[
                    'id' => (string) \Illuminate\Support\Str::uuid(),
                    'kind' => 'submit',
                    'processing_mode' => $processing['mode'],
                    'ignore_dimensions' => (bool) $processing['ignore_dimensions'],
                    'requested_by' => auth()->id(),
                    'requested_at' => now()->toIso8601String(),
                ]],
            ]),
        ]);
    }

    private function dispatchOrFail(VideoSource $source): VideoSource
    {
        $operationId = (string) data_get($source->metadata, 'dispatch.operation_id');
        $result = $this->dispatchReserved($source->id, $operationId);
        if ($result['outcome'] === 'dispatched' || $result['outcome'] === 'skipped') {
            return ($result['source'] ?? $source)->fresh();
        }

        $error = (string) ($result['error'] ?? 'Teletyde did not accept the Telescope import.');
        $this->markDispatchFailed($source->id, $operationId, $error);

        throw new \RuntimeException($error);
    }

    private function applyDispatchResult(int $sourceId, string $operationId, array $result): ?VideoSource
    {
        return DB::transaction(function () use ($sourceId, $operationId, $result): ?VideoSource {
            $source = VideoSource::query()->lockForUpdate()->find($sourceId);
            if (! $source) {
                return null;
            }
            $metadata = (array) $source->metadata;
            if (data_get($metadata, 'dispatch.operation_id') !== $operationId) {
                return $source;
            }

            if (! ($result['ok'] ?? false)) {
                $metadata['dispatch'] = array_merge((array) ($metadata['dispatch'] ?? []), [
                    'status' => self::DISPATCH_RETRYING,
                    'error' => self::safeError((string) ($result['error'] ?? 'Teletyde did not accept the Telescope import.')),
                    'status_code' => $result['status_code'] ?? null,
                ]);
                $metadata['last_message'] = 'Teletyde did not confirm the submission yet. It will be retried automatically.';
                $source->update(['metadata' => $metadata]);

                return $source->fresh();
            }

            $this->markDispatched($source, (string) $result['job_id']);

            return $source->fresh();
        });
    }

    /** Caller holds the row lock. */
    private function markDispatched(VideoSource $source, string $jobId): void
    {
        $metadata = (array) $source->metadata;
        $metadata['telescope_job_id'] = $jobId;
        $metadata['submitted_at'] = $metadata['submitted_at'] ?? now()->toIso8601String();
        $metadata['dispatch'] = array_merge((array) ($metadata['dispatch'] ?? []), [
            'status' => self::DISPATCH_DISPATCHED,
            'dispatched_at' => now()->toIso8601String(),
            'error' => null,
        ]);
        // A fast callback may already have advanced the status; never move it back.
        if (in_array((string) ($metadata['telescope_status'] ?? ''), ['', 'submitting', 'queued'], true)) {
            $metadata['telescope_status'] = 'queued';
            $metadata['last_message'] = 'Waiting in queue.';
        }
        $source->update([
            'processing_job_id' => $jobId,
            'metadata' => $metadata,
        ]);
    }

    /** Errors are shown to staff; never echo URLs or tokens back. */
    public static function safeError(string $error): string
    {
        $error = preg_replace('~https?://\S+~i', '[url]', $error) ?? $error;
        $error = preg_replace('~(token|secret|api_key|password)=\S+~i', '$1=[redacted]', $error) ?? $error;

        return \Illuminate\Support\Str::limit(trim($error), 500);
    }

    public function sync(VideoSource $source): VideoSource
    {
        $jobId = (string) ($source->processing_job_id ?: data_get($source->metadata, 'telescope_job_id'));
        if ($jobId === '') {
            throw new \RuntimeException('This Telescope source has no Teletyde job ID.');
        }

        $response = $this->telebot->telescopeJobStatus($jobId);
        if (! ($response['ok'] ?? false)) {
            throw new \RuntimeException((string) ($response['error'] ?? 'Could not read Telescope job status.'));
        }

        return $this->applyStatus($source, (array) ($response['data'] ?? []));
    }

    /** Teletyde's terminal message for a confirmed display-aspect validation failure. */
    public const DISPLAY_ASPECT_FAILURE_MARKER = 'output display aspect ratio differs from the source';

    public static function isDisplayAspectFailure(VideoSource $source): bool
    {
        return in_array((string) data_get($source->metadata, 'telescope_status'), ['failed', 'cancelled'], true)
            && str_contains(strtolower((string) data_get($source->metadata, 'last_error')), self::DISPLAY_ASPECT_FAILURE_MARKER);
    }

    /**
     * Verified contract: POST /api/worker/telescope/jobs/{id}/retry takes no
     * body and requeues the job with the processing it was created with, and
     * a repeated create for the same portal source returns the original job.
     * Teletyde therefore cannot change processing options on a retry yet.
     */
    public static function retryAcceptsProcessingChanges(): bool
    {
        return false;
    }

    public function retry(VideoSource $source, string $kind = 'retry', ?int $actorId = null): VideoSource
    {
        $jobId = (string) ($source->processing_job_id ?: data_get($source->metadata, 'telescope_job_id'));
        if ($jobId === '') {
            throw new \RuntimeException('Teletyde never accepted this import, so there is no job to retry. Use “Retry submission”.');
        }
        $response = $this->telebot->retryTelescopeJob($jobId);
        if (! ($response['ok'] ?? false)) {
            throw new \RuntimeException(self::safeError((string) ($response['error'] ?? 'Telescope retry was not accepted.')));
        }

        return DB::transaction(function () use ($source, $response, $kind, $actorId): VideoSource {
            $locked = VideoSource::query()->lockForUpdate()->findOrFail($source->id);
            $attempt = (int) data_get($response, 'data.attempt', (int) data_get($locked->metadata, 'telescope_attempt', 0) + 1);
            $log = array_slice((array) data_get($locked->metadata, 'attempt_log', []), -9);
            $log[] = [
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'kind' => $kind,
                'telescope_attempt' => $attempt,
                'processing_mode' => data_get($locked->metadata, 'processing.mode'),
                'ignore_dimensions' => (bool) data_get($locked->metadata, 'processing.ignore_dimensions', false),
                'previous_error' => data_get($locked->metadata, 'last_error'),
                'requested_by' => $actorId ?? auth()->id(),
                'requested_at' => now()->toIso8601String(),
            ];
            $metadata = array_merge((array) $locked->metadata, [
                'telescope_status' => 'queued',
                'telescope_progress' => 0,
                'last_error' => null,
                'last_message' => 'Telescope retry accepted by Teletyde.',
                'telescope_attempt' => $attempt,
                'stage_progress' => 0,
                'retry_requested_at' => now()->toIso8601String(),
                'attempt_log' => $log,
            ]);
            $locked->update(['is_active' => false, 'metadata' => $metadata]);

            return $locked->fresh();
        });
    }

    /**
     * "Edit & retry" for a failed Telegram import. The link and preset are
     * kept. Retrying with unchanged processing uses the verified retry
     * contract; asking for a processing change is refused (never faked).
     *
     * @param  array{ignore_dimensions?: bool}  $changes
     */
    public function editAndRetry(VideoSource $source, array $changes, ?int $actorId = null): VideoSource
    {
        if (! in_array((string) data_get($source->metadata, 'telescope_status'), ['failed', 'cancelled'], true)) {
            throw new \RuntimeException('Only a failed or cancelled Telescope import can be edited and retried.');
        }

        $current = (bool) data_get($source->metadata, 'processing.ignore_dimensions', false);
        $requested = (bool) ($changes['ignore_dimensions'] ?? $current);
        if ($requested !== $current && ! self::retryAcceptsProcessingChanges()) {
            throw new \RuntimeException('Teletyde\'s retry endpoint cannot change processing options yet, so “Ignore source display dimensions” cannot be applied to this attempt.');
        }

        return $this->retry($source, 'edit_retry', $actorId);
    }

    public function cancel(VideoSource $source): VideoSource
    {
        $jobId = (string) ($source->processing_job_id ?: data_get($source->metadata, 'telescope_job_id'));
        $response = $this->telebot->cancelTelescopeJob($jobId);
        if (! ($response['ok'] ?? false)) {
            throw new \RuntimeException((string) ($response['error'] ?? 'Telescope cancellation was not accepted.'));
        }

        return $this->applyStatus($source, array_merge((array) ($response['data'] ?? []), [
            'job_id' => $jobId,
            'status' => (string) data_get($response, 'data.status', 'cancelled'),
        ]));
    }

    public function destroy(VideoSource $source): VideoSource
    {
        $jobId = (string) ($source->processing_job_id ?: data_get($source->metadata, 'telescope_job_id'));
        if ($jobId === '') {
            throw new \RuntimeException('This Telescope source has no Teletyde job ID.');
        }

        $response = $this->telebot->destroyTelescopeJob($jobId);
        if (! ($response['ok'] ?? false)) {
            throw new \RuntimeException((string) ($response['error'] ?? 'Telescope temporary storage could not be cleared.'));
        }

        // A Telescope destroy only clears the VPS working directory. The
        // response retains the verified object result, so immediately apply it
        // instead of leaving a playable object inactive until another sync.
        $updated = $this->applyStatus($source, array_merge((array) ($response['data'] ?? []), [
            'job_id' => $jobId,
            'status' => (string) data_get($response, 'data.status', 'destroyed'),
        ]));
        $metadata = array_merge((array) $updated->metadata, [
            'temporary_storage_cleared_at' => now()->toIso8601String(),
            'last_message' => 'Teletyde temporary storage cleared. Remote output was preserved.',
        ]);
        $updated->update(['metadata' => $metadata]);

        return $updated->fresh();
    }

    public function applyEvent(VideoSource $source, array $event): VideoSource
    {
        return $this->applyStatus($source, [
            'job_id' => $event['job_id'] ?? $source->processing_job_id,
            'status' => $event['status'] ?? $event['event_type'] ?? 'queued',
            'progress' => $event['progress'] ?? 0,
            'bytes_total' => $event['bytes_total'] ?? 0,
            'bytes_transferred' => $event['bytes_transferred'] ?? 0,
            'file_name' => $event['file_name'] ?? null,
            'mime_type' => $event['mime_type'] ?? null,
            'last_error' => $event['error'] ?? null,
            'result' => $event['storage'] ?? null,
            ...array_intersect_key($event, array_flip([
                'attempt', 'stage', 'stage_progress', 'download_progress', 'processing_progress', 'upload_progress',
                'elapsed_seconds', 'eta_seconds', 'metrics', 'processing_result', 'processing', 'output_metadata', 'occurred_at',
            ])),
        ]);
    }

    private function applyStatus(VideoSource $source, array $job): VideoSource
    {
        return DB::transaction(function () use ($source, $job): VideoSource {
            $locked = VideoSource::query()->lockForUpdate()->findOrFail($source->id);

            return $this->applyLockedStatus($locked, $job);
        });
    }

    private function applyLockedStatus(VideoSource $source, array $job): VideoSource
    {
        $reportedStatus = (string) ($job['status'] ?? 'queued');
        $result = (array) ($job['result'] ?? []);
        // Teletyde retains the verified object result when a job is destroyed;
        // only its temporary VPS files are deleted. Treat that as a ready
        // source, while retaining the raw remote state in metadata for audit.
        $hasPreservedObject = $reportedStatus === 'destroyed'
            && filter_var(trim((string) ($result['public_url'] ?? '')), FILTER_VALIDATE_URL);
        $status = $hasPreservedObject ? 'ready' : $reportedStatus;
        $currentStatus = (string) data_get($source->metadata, 'telescope_status', '');
        $currentAttempt = (int) data_get($source->metadata, 'telescope_attempt', 0);
        $attempt = (int) ($job['attempt'] ?? $currentAttempt);
        if ($attempt < $currentAttempt) {
            return $source;
        }
        $newAttempt = $attempt > $currentAttempt;
        $terminalStatuses = ['ready', 'failed', 'cancelled', 'destroyed'];
        if (! $newAttempt && in_array($currentStatus, $terminalStatuses, true) && $status !== $currentStatus
            && ! $hasPreservedObject) {
            return $source->fresh();
        }

        $statusOrder = [
            'submitting' => 0,
            'queued' => 1,
            'waiting_for_slot' => 2,
            'waiting_for_process' => 2,
            'resolving' => 3,
            'waiting_for_space' => 3,
            'transferring' => 4,
            'streaming' => 4,
            'downloading' => 4,
            'retrying' => 4,
            'probing' => 5,
            'inspecting' => 5,
            'waiting_for_media' => 5,
            'processing' => 6,
            'preparing_mp4' => 6,
            'converting_audio' => 6,
            'optimizing_video' => 6,
            'validating' => 7,
            'waiting_for_upload' => 7,
            'uploading' => 8,
            'verifying' => 9,
            'callback_pending' => 10,
            'ready' => 11,
        ];
        if (! $newAttempt && isset($statusOrder[$currentStatus], $statusOrder[$status])
            && $statusOrder[$status] < $statusOrder[$currentStatus]) {
            return $source->fresh();
        }

        $progress = max(
            $newAttempt ? 0 : (int) data_get($source->metadata, 'telescope_progress', 0),
            min(100, max(0, (int) ($job['progress'] ?? 0))),
        );
        $metadata = array_merge((array) $source->metadata, [
            'telescope_job_id' => (string) ($job['job_id'] ?? $source->processing_job_id),
            'telescope_status' => $status,
            'telescope_attempt' => $attempt,
            'telescope_progress' => $progress,
            'bytes_total' => (int) ($job['bytes_total'] ?? 0),
            'bytes_transferred' => (int) ($job['bytes_transferred'] ?? 0),
            'last_error' => $job['last_error'] ?? null,
            'last_message' => $this->statusMessage($status),
            'telescope_last_sync_at' => now()->toIso8601String(),
        ]);
        if ($reportedStatus === 'destroyed') {
            $metadata['telescope_remote_status'] = 'destroyed';
            $metadata['temporary_storage_cleared_at'] = $metadata['temporary_storage_cleared_at'] ?? now()->toIso8601String();
            if ($hasPreservedObject) {
                $metadata['last_message'] = 'Validated object storage output remains available; Teletyde temporary storage was cleared.';
            }
        }

        foreach (['stage', 'stage_progress', 'download_progress', 'processing_progress', 'upload_progress', 'elapsed_seconds', 'eta_seconds', 'output_metadata'] as $key) {
            if (array_key_exists($key, $job)) {
                $metadata[$key] = $job[$key];
            }
        }
        if (is_array($job['processing'] ?? null)) {
            $metadata['effective_processing'] = $job['processing'];
        }
        $processingResult = $job['processing_result'] ?? $job['metrics'] ?? null;
        if (is_array($processingResult) && $processingResult !== []) {
            $metadata['processing_result'] = $processingResult;
            $metrics = array_merge($processingResult, [
                'processing_method' => $processingResult['method'] ?? null,
                'processing_duration' => $processingResult['duration_seconds'] ?? null,
            ]);
            $sourceSize = (int) ($metrics['source_size'] ?? 0);
            $outputSize = (int) ($metrics['output_size'] ?? 0);
            if ($sourceSize > 0 && $outputSize > 0) {
                $metrics['bytes_saved'] = $sourceSize - $outputSize;
                $metrics['percentage_saved'] = round(100 * ($sourceSize - $outputSize) / $sourceSize, 2);
            }
            $metadata['metrics'] = $metrics;
            $metadata['output_metadata'] = $processingResult['output_probe'] ?? $metadata['output_metadata'] ?? [];
        }

        $updates = ['metadata' => $metadata];
        if ($status === 'ready') {
            if (($metadata['processing_contract_version'] ?? null) === 1
                && (data_get($metadata, 'processing_result.validation.passed') !== true
                    || (int) data_get($metadata, 'processing_result.output_size', 0) !== (int) ($result['bytes'] ?? -1))) {
                throw new \RuntimeException('Telescope completion requires a validated final media result matching the stored object size.');
            }
            $publicUrl = trim((string) ($result['public_url'] ?? ''));
            if (! filter_var($publicUrl, FILTER_VALIDATE_URL)) {
                throw new \RuntimeException('Telescope reported a ready object without a valid public URL.');
            }
            $format = strtolower((string) pathinfo(parse_url($publicUrl, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION));
            $output = (array) ($metadata['output_metadata'] ?? []);
            $updates = array_merge($updates, [
                'url' => $publicUrl,
                'file_path' => null,
                'format' => $format ?: ((string) ($source->format ?: 'mp4')),
                'file_size' => (int) ($result['bytes'] ?? $job['bytes_total'] ?? 0) ?: null,
                'duration_seconds' => isset($output['duration_seconds']) ? (int) round((float) $output['duration_seconds']) : $source->duration_seconds,
                'storage_disk' => (string) ($result['storage_target'] ?? ''),
                'storage_bucket' => (string) ($result['bucket'] ?? ''),
                'storage_object_key' => (string) ($result['object_key'] ?? ''),
                'storage_target_key' => (string) ($result['storage_target'] ?? '') ?: null,
                'health_status' => 'healthy',
                'verified_at' => now(),
                'is_active' => (bool) ($metadata['requested_active'] ?? true),
            ]);
        } elseif ($status === 'failed' || $status === 'cancelled') {
            $updates['is_active'] = false;
        }

        $source->update($updates);
        $updated = $source->fresh();
        if ($status === 'ready' && (bool) ($metadata['requested_primary'] ?? $updated->is_primary)) {
            app(MediaSourceSelectionService::class)->promoteIfHealthy($updated, 'telescope_validated_output');
            $updated->refresh();
        }
        $this->syncCreatorSubmission($updated, $status, $metadata);

        return $updated;
    }

    private function statusMessage(string $status): string
    {
        return match ($status) {
            'queued' => 'Waiting in queue.',
            'waiting_for_slot' => 'Waiting in queue for an available transfer slot.',
            'waiting_for_process' => 'Waiting for another worker process to release this source.',
            'resolving' => 'Resolving Telegram channel and message.',
            'waiting_for_space' => 'Waiting for enough temporary disk space.',
            'transferring', 'downloading' => 'Downloading Telegram media.',
            'streaming' => 'Streaming remote video directly into object storage.',
            'retrying' => 'Telegram transfer paused and will retry automatically.',
            'probing', 'inspecting' => 'Inspecting media streams and selecting the fastest safe operation.',
            'waiting_for_media' => 'Waiting for an available media optimization slot.',
            'preparing_mp4' => 'Preparing MP4 while preserving compatible streams.',
            'converting_audio' => 'Preserving video and converting audio for playback.',
            'processing', 'optimizing_video' => 'Optimizing video with the selected quality profile.',
            'validating' => 'Checking the completed media and its duration before upload.',
            'waiting_for_upload' => 'Waiting for an available object-storage upload slot.',
            'uploading' => 'Uploading validated media into object storage.',
            'verifying' => 'Verifying the stored object.',
            'callback_pending' => 'Object ready; Portal callback delivery is pending.',
            'ready' => 'Validated Telegram media is ready in object storage.',
            'failed' => 'Telescope import failed. Review the error and retry.',
            'cancelled' => 'Telescope import was cancelled.',
            default => ucfirst(str_replace('_', ' ', $status)).'.',
        };
    }

    /**
     * Telescope is also used by administrators, so only explicitly tagged
     * Creator Program sources update creator workflow records.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function syncCreatorSubmission(VideoSource $source, string $telescopeStatus, array $metadata): void
    {
        $submissionId = trim((string) ($metadata['creator_submission_id'] ?? ''));
        if ($submissionId === '') {
            return;
        }

        $submission = CreatorContentSubmission::query()->find($submissionId);
        $content = $source->sourceable;
        if (! $submission || ! $content || $submission->content_type !== $content::class
            || (string) $submission->content_id !== (string) $content->getKey()) {
            return;
        }
        if (isset($metadata['creator_user_id']) && (int) $metadata['creator_user_id'] !== (int) $submission->user_id) {
            return;
        }

        $processingStatus = match ($telescopeStatus) {
            'ready' => 'ready',
            'failed', 'cancelled' => 'processing_failed',
            'submitting', 'queued', 'waiting_for_slot', 'waiting_for_process' => 'queued',
            default => 'processing',
        };
        $failed = $processingStatus === 'processing_failed';
        $attributes = [
            'video_source_id' => $source->id,
            'processing_job_id' => $source->processing_job_id,
            'progress_percent' => (int) ($metadata['telescope_progress'] ?? 0),
            'processing_stage' => $this->creatorFriendlyStage($telescopeStatus),
            'status_message' => (string) ($metadata['last_message'] ?? $this->statusMessage($telescopeStatus)),
            'failure_reason' => $failed ? (string) ($metadata['last_error'] ?? 'Telescope processing failed.') : null,
            'processing_profile' => (array) ($metadata['processing'] ?? []),
            'result_metadata' => $failed
                ? array_filter([
                    'error_code' => 'TELESCOPE_PROCESSING_FAILED',
                    'retryable' => $telescopeStatus === 'cancelled' || ! str_contains(strtolower((string) ($metadata['last_error'] ?? '')), 'source limit'),
                    'action_required' => str_contains(strtolower((string) ($metadata['last_error'] ?? '')), 'source limit'),
                ], static fn (mixed $value): bool => $value !== null)
                : ($processingStatus === 'ready' ? [
                    'output_format' => $source->format,
                    'file_size_bytes' => $source->file_size,
                    'metrics' => $metadata['metrics'] ?? [],
                ] : (array) $submission->result_metadata),
            'completed_at' => $processingStatus === 'ready' ? now() : null,
        ];

        if ($submission->processing_status !== $processingStatus) {
            $this->workflow->markProcessing($content, $submission, $processingStatus, $attributes);

            return;
        }

        $submission->update(array_merge(['processing_status' => $processingStatus], $attributes));
        $content->forceFill(['processing_status' => $processingStatus])->save();
    }

    private function creatorFriendlyStage(string $status): string
    {
        return match ($status) {
            'submitting', 'queued', 'waiting_for_slot' => 'Waiting to process',
            'waiting_for_process' => 'Waiting for processing slot',
            'resolving' => 'Checking Telegram source',
            'waiting_for_space' => 'Waiting for processing capacity',
            'transferring', 'downloading' => 'Fetching source',
            'streaming' => 'Transferring remote video',
            'retrying' => 'Retrying Telegram fetch',
            'probing', 'inspecting' => 'Inspecting video',
            'waiting_for_media' => 'Waiting for video optimizer',
            'processing', 'preparing_mp4', 'converting_audio', 'optimizing_video' => 'Optimizing video',
            'validating', 'verifying' => 'Checking playback',
            'waiting_for_upload' => 'Waiting to upload optimized video',
            'uploading' => 'Uploading optimized video',
            'ready' => 'Ready to publish',
            'failed', 'cancelled' => 'Processing failed',
            default => 'Processing video',
        };
    }
}
