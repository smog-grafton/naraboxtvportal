<div class="space-y-4">
    <p>{{ data_get($source->metadata, 'last_message', 'Waiting for worker status.') }}</p>
    @if (filled(data_get($source->metadata, 'last_error')))
        <p class="text-danger-600">{{ data_get($source->metadata, 'last_error') }}</p>
    @endif
    <dl class="grid grid-cols-2 gap-2 text-sm">
        <dt>Job</dt><dd>{{ $source->processing_job_id }}</dd>
        <dt>Profile</dt><dd>{{ \App\Services\Media\TelegramProcessingProfile::MODES[data_get($source->metadata, 'processing.mode', '')] ?? 'Legacy original import' }}</dd>
        <dt>Destination</dt><dd>{{ $source->storage_target_key ?? 'Automatic' }}</dd>
        <dt>Selected operation</dt><dd>{{ data_get($source->metadata, 'metrics.processing_method', 'Awaiting inspection') }}</dd>
    </dl>
    <details>
        <summary class="cursor-pointer font-medium">Technical diagnostics</summary>
        <pre class="mt-2 max-h-96 overflow-auto whitespace-pre-wrap rounded-lg bg-gray-50 p-3 text-xs dark:bg-gray-900">{{ json_encode(\Illuminate\Support\Arr::only((array) $source->metadata, ['processing', 'effective_processing', 'telescope_attempt', 'stage', 'stage_progress', 'metrics', 'output_metadata']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
    </details>
</div>
