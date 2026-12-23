<?php

namespace App\Filament\Resources\Concerns;

use App\Models\VideoSource;
use App\Services\ContentCreation\SourceDefaults;
use App\Services\ContentCreation\TemplateSettings;
use App\Services\ContentCreation\VideoSourceProvisioner;
use App\Services\Media\TelegramProcessingProfile;
use App\Services\TelescopeImportService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Tables;
use Illuminate\Validation\ValidationException;

trait ManagesTelescopeVideoSources
{
    /** @var array<string, string>|null */
    private ?array $cachedSourceDefaults = null;

    /**
     * Defaults for a new source on this owner: the title's stored snapshot,
     * else its VJ's default template, else Standard (episodes inherit from
     * their show). Never applied to existing sources.
     *
     * @return array{type: string, quality: string, format: string, storage_target: string, processing_mode: string}
     */
    protected function quickSourceDefaults(): array
    {
        return $this->cachedSourceDefaults ??= app(SourceDefaults::class)->forOwner($this->getOwnerRecord());
    }

    protected function defaultProcessingMode(?string $type): string
    {
        $defaults = $this->quickSourceDefaults();
        $mode = $defaults['processing_mode'];
        if ($type === 'telescope_remote_url' && $defaults['type'] !== 'telescope_remote_url') {
            return 'direct_transfer';
        }

        return $type === 'telescope' && $mode === 'direct_transfer' ? 'auto' : $mode;
    }

    /** @return array<int, string> */
    protected function telescopeSourceTypes(): array
    {
        return ['telescope', 'telescope_remote_url'];
    }

    protected function isTelescopeSource(VideoSource $record): bool
    {
        return in_array($record->type, $this->telescopeSourceTypes(), true);
    }

    /** @return array<string, string> */
    protected function telescopeProcessingModes(string $type): array
    {
        $modes = TelegramProcessingProfile::MODES;
        if ($type !== 'telescope_remote_url') {
            unset($modes['direct_transfer']);
        }

        return $modes;
    }

    protected function telescopeProcessingSection(): Forms\Components\Section
    {
        return Forms\Components\Section::make('Processing')
            ->visible(fn (Forms\Get $get): bool => in_array($get('type'), $this->telescopeSourceTypes(), true))
            ->description(fn (?VideoSource $record): string => $record
                ? 'These settings belong to the submitted job. Create another source to use a different profile.'
                : 'Direct Transfer streams original URL bytes to storage. Remux and optimization modes safely inspect and process the source on Teletyde.')
            ->columns(2)
            ->schema([
                Forms\Components\Select::make('processing.mode')
                    ->label('Processing Mode')
                    ->options(fn (Forms\Get $get): array => $this->telescopeProcessingModes((string) $get('type')))
                    ->default(fn (Forms\Get $get): string => $this->defaultProcessingMode($get('type')))
                    ->required()->native(false)->live()
                    ->disabled(fn (?VideoSource $record): bool => $record !== null)
                    ->afterStateUpdated(function (?string $state, Forms\Set $set): void {
                        foreach (TelegramProcessingProfile::normalize(['mode' => $state ?? 'auto']) as $key => $value) {
                            $set('processing.'.$key, $value);
                        }
                    })
                    ->helperText(fn (Forms\Get $get): string => TelegramProcessingProfile::description((string) $get('processing.mode')))
                    ->columnSpanFull(),
                Forms\Components\TextInput::make('processing.rf')
                    ->label('RF quality')->numeric()->minValue(18)->maxValue(30)->step(1)
                    ->default(fn (Forms\Get $get): int => TemplateSettings::rfForMode($this->defaultProcessingMode($get('type'))) ?? 23)
                    ->visible(fn (Forms\Get $get): bool => TelegramProcessingProfile::compresses((string) $get('processing.mode')))
                    ->disabled(fn (?VideoSource $record): bool => $record !== null)
                    ->helperText('Lower values retain more detail. Higher values usually save space. Final size is measured after processing; it is not guaranteed.'),
                Forms\Components\Select::make('processing.target_height')
                    ->label('Maximum resolution')
                    ->options([480 => '480p', 720 => '720p', 1080 => '1080p'])
                    ->placeholder('Keep source resolution')
                    ->visible(fn (Forms\Get $get): bool => $get('processing.mode') === 'custom')
                    ->disabled(fn (?VideoSource $record): bool => $record !== null)
                    ->helperText('Preserves aspect ratio and never enlarges smaller sources.'),
                Forms\Components\Select::make('processing.max_frame_rate')
                    ->label('Maximum frame rate')
                    ->options(array_combine(TelegramProcessingProfile::FRAME_RATES, array_map(fn (int $rate): string => $rate.' fps', TelegramProcessingProfile::FRAME_RATES)))
                    ->placeholder('Preserve source rate')
                    ->visible(fn (Forms\Get $get): bool => $get('processing.mode') === 'custom')
                    ->disabled(fn (?VideoSource $record): bool => $record !== null)
                    ->helperText('A ceiling only. Films at 23.976 fps remain at their original rate.'),
                Forms\Components\Select::make('processing.encoder_preset')
                    ->label('Encoding speed')
                    ->options(['veryfast' => 'Very fast — Recommended', 'faster' => 'Faster', 'fast' => 'Fast'])
                    ->default('veryfast')
                    ->visible(fn (Forms\Get $get): bool => $get('processing.mode') === 'custom')
                    ->disabled(fn (?VideoSource $record): bool => $record !== null),
                Forms\Components\Toggle::make('processing.fast_start')
                    ->label('Optimize for progressive playback')->default(true)
                    ->visible(fn (Forms\Get $get): bool => $get('processing.mode') === 'custom')
                    ->disabled(fn (?VideoSource $record): bool => $record !== null),
                Forms\Components\Toggle::make('processing.ignore_dimensions')
                    ->label('Ignore source display dimensions')
                    ->default(false)
                    ->visible(fn (Forms\Get $get): bool => ! in_array($get('processing.mode'), ['keep_original', 'direct_transfer'], true))
                    ->disabled(fn (?VideoSource $record): bool => $record !== null)
                    ->helperText('Use only for a Telegram video with broken or misleading display-aspect metadata. Teletyde will encode from the decoded pixel dimensions and retain all other safety checks.'),
                Forms\Components\TextInput::make('processing.audio_stream_index')
                    ->label('Audio stream index (optional)')->integer()->minValue(0)->maxValue(255)
                    ->visible(fn (Forms\Get $get): bool => $get('processing.mode') !== 'direct_transfer')
                    ->disabled(fn (?VideoSource $record): bool => $record !== null)
                    ->helperText('Leave empty for the intended default track. If the movie has ambiguous audio tracks, inspect the diagnostic report and select the VJ audio stream explicitly.'),
            ]);
    }

    protected function telescopeProgressDescription(VideoSource $record): ?string
    {
        if (! $this->isTelescopeSource($record)) {
            return null;
        }
        $parts = [((int) data_get($record->metadata, 'telescope_progress', 0)).'%'];
        if (is_numeric($elapsed = data_get($record->metadata, 'elapsed_seconds'))) {
            $parts[] = gmdate((float) $elapsed >= 3600 ? 'H:i:s' : 'i:s', (int) $elapsed).' elapsed';
        }
        if (is_numeric($eta = data_get($record->metadata, 'eta_seconds'))) {
            $parts[] = gmdate((float) $eta >= 3600 ? 'H:i:s' : 'i:s', (int) $eta).' remaining';
        }
        $parts[] = (string) data_get($record->metadata, 'last_message', '');

        return implode(' · ', $parts);
    }

    protected function telescopeResultColumns(): array
    {
        return [
            Tables\Columns\TextColumn::make('metadata.processing.mode')->label('Processing profile')
                ->formatStateUsing(fn (?string $state): string => TelegramProcessingProfile::MODES[$state] ?? $state ?? '—')->toggleable(),
            Tables\Columns\TextColumn::make('metadata.metrics.processing_method')->label('Operation')
                ->formatStateUsing(fn (?string $state): string => ucfirst(str_replace('_', ' ', $state ?? '—')))->toggleable(),
            Tables\Columns\TextColumn::make('metadata.metrics.source_size')->label('Original size')
                ->formatStateUsing(fn ($state): string => \Illuminate\Support\Number::fileSize((int) $state))->toggleable(),
            Tables\Columns\TextColumn::make('metadata.metrics.output_size')->label('Final size')
                ->formatStateUsing(fn ($state): string => \Illuminate\Support\Number::fileSize((int) $state))->toggleable(),
            Tables\Columns\TextColumn::make('metadata.metrics.percentage_saved')->label('Space saved')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 1).'%')
                ->description(fn (VideoSource $record): ?string => is_numeric($bytes = data_get($record->metadata, 'metrics.bytes_saved'))
                    ? \Illuminate\Support\Number::fileSize(abs((int) $bytes)).((int) $bytes < 0 ? ' larger' : ' saved') : null)->toggleable(),
            Tables\Columns\TextColumn::make('metadata.metrics.processing_duration')->label('Processing time')
                ->formatStateUsing(fn ($state): string => number_format((float) $state, 1).' s')->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    private function createOrUpdateTelescopeVideoSource(?VideoSource $record, array $data, string $assetType): VideoSource
    {
        if ($record) {
            $record->update([
                'quality' => (string) ($data['quality'] ?? $record->quality ?? 'auto'),
                'format' => (string) ($data['format'] ?? $record->format ?? 'auto'),
                'is_primary' => data_get($record->metadata, 'telescope_status') === 'ready' ? (bool) ($data['is_primary'] ?? $record->is_primary) : false,
                'is_active' => data_get($record->metadata, 'telescope_status') === 'ready' && (bool) ($data['is_active'] ?? $record->is_active),
                'metadata' => array_merge((array) $record->metadata, [
                    'requested_active' => (bool) ($data['is_active'] ?? data_get($record->metadata, 'requested_active', true)),
                    'requested_primary' => (bool) ($data['is_primary'] ?? data_get($record->metadata, 'requested_primary', false)),
                ]),
            ]);

            return $record->fresh();
        }

        // Same application action as quick create: validated before any
        // write, one reserved row per submission, Teletyde called after
        // commit. Only this form's explicit toggle may ignore dimensions.
        try {
            return app(VideoSourceProvisioner::class)->reserve($this->getOwnerRecord(), $data, [
                'created_via' => 'relation_manager',
                'submission_key' => $data['submission_key'] ?? null,
                'requested_by' => auth()->id(),
            ], allowIgnoreDimensions: true);
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $key => $messages) {
                $field = match ($key) {
                    'link' => 'url',
                    'storage_target' => 'nbx_storage_target',
                    'processing_mode' => 'processing.mode',
                    default => $key,
                };
                $errors['mountedTableActionsData.0.'.$field] = $messages;
            }
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return array<int, \Filament\Tables\Actions\Action> */
    protected function telescopeTableActions(): array
    {
        return [
            Tables\Actions\Action::make('telescope_diagnostics')
                ->label('Processing details')->icon('heroicon-o-information-circle')
                ->visible(fn (VideoSource $record): bool => $this->isTelescopeSource($record))
                ->modalHeading('Telegram processing details')->modalSubmitAction(false)->modalCancelActionLabel('Close')
                ->modalContent(fn (VideoSource $record) => view('filament.resources.telescope-processing-details', ['source' => $record])),
            Tables\Actions\Action::make('telescope_cancel')
                ->label('Cancel Telescope')->icon('heroicon-o-stop-circle')->color('danger')
                ->visible(fn (VideoSource $record): bool => $this->isTelescopeSource($record)
                    && ! in_array(data_get($record->metadata, 'telescope_status'), ['ready', 'failed', 'cancelled'], true))
                ->action(function (VideoSource $record): void {
                    try {
                        app(TelescopeImportService::class)->cancel($record);
                        Notification::make()->success()->title('Telescope cancellation accepted')->send();
                    } catch (\Throwable $exception) {
                        Notification::make()->danger()->title('Telescope cancellation failed')->body($exception->getMessage())->send();
                    }
                }),
            Tables\Actions\Action::make('telescope_sync')
                ->label('Refresh Telescope')
                ->icon('heroicon-o-arrow-path')
                ->visible(fn (VideoSource $record): bool => $this->isTelescopeSource($record))
                ->action(function (VideoSource $record): void {
                    try {
                        app(TelescopeImportService::class)->sync($record);
                        Notification::make()->success()->title('Telescope status refreshed')->send();
                    } catch (\Throwable $exception) {
                        Notification::make()->danger()->title('Telescope refresh failed')->body($exception->getMessage())->send();
                    }
                }),
            Tables\Actions\Action::make('telescope_retry_submission')
                ->label('Retry submission')
                ->icon('heroicon-o-paper-airplane')
                ->color('warning')
                ->visible(fn (VideoSource $record): bool => $this->isTelescopeSource($record)
                    && data_get($record->metadata, 'dispatch.status') === TelescopeImportService::DISPATCH_FAILED
                    && ! $record->processing_job_id && ! data_get($record->metadata, 'telescope_job_id'))
                ->requiresConfirmation()
                ->modalDescription('Teletyde never accepted this import. The same source is queued again; no duplicate source is created.')
                ->action(function (VideoSource $record): void {
                    try {
                        app(TelescopeImportService::class)->requeueDispatch($record);
                        Notification::make()->success()->title('Submission queued again')->send();
                    } catch (\Throwable $exception) {
                        Notification::make()->danger()->title('Could not queue the submission')
                            ->body(TelescopeImportService::safeError($exception->getMessage()))->send();
                    }
                }),
            Tables\Actions\Action::make('telescope_edit_retry')
                ->label('Edit & retry')
                ->icon('heroicon-o-pencil-square')
                ->color('warning')
                ->visible(fn (VideoSource $record): bool => $this->isTelescopeSource($record)
                    && TelescopeImportService::isDisplayAspectFailure($record)
                    && ($record->processing_job_id || data_get($record->metadata, 'telescope_job_id')))
                ->modalHeading('Edit & retry — display aspect failure')
                ->modalDescription('Teletyde rejected the output because its display aspect ratio differs from the source.')
                ->fillForm(fn (VideoSource $record): array => [
                    'ignore_dimensions' => (bool) data_get($record->metadata, 'processing.ignore_dimensions', false),
                ])
                ->form([
                    Forms\Components\Toggle::make('ignore_dimensions')
                        ->label('Ignore source display dimensions on this attempt')
                        ->disabled(fn (): bool => ! TelescopeImportService::retryAcceptsProcessingChanges())
                        ->helperText(fn (): string => TelescopeImportService::retryAcceptsProcessingChanges()
                            ? 'Applies to this new attempt only.'
                            : 'Unavailable: Teletyde\'s retry endpoint (POST /api/worker/telescope/jobs/{id}/retry) accepts no processing changes, so this option cannot be applied to a retry. To use it, add a new Telescope source with “Ignore source display dimensions” enabled.'),
                ])
                ->modalSubmitActionLabel('Retry with the same settings')
                ->action(function (VideoSource $record, array $data): void {
                    try {
                        app(TelescopeImportService::class)->editAndRetry($record, [
                            'ignore_dimensions' => (bool) ($data['ignore_dimensions'] ?? data_get($record->metadata, 'processing.ignore_dimensions', false)),
                        ], auth()->id());
                        Notification::make()->success()->title('Telescope retry queued')->send();
                    } catch (\Throwable $exception) {
                        Notification::make()->danger()->title('Telescope retry failed')
                            ->body(TelescopeImportService::safeError($exception->getMessage()))->send();
                    }
                }),
            Tables\Actions\Action::make('telescope_retry')
                ->label('Retry Telescope')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->visible(fn (VideoSource $record): bool => $this->isTelescopeSource($record)
                    && in_array(data_get($record->metadata, 'telescope_status'), ['failed', 'cancelled'], true)
                    && ($record->processing_job_id || data_get($record->metadata, 'telescope_job_id')))
                ->requiresConfirmation()
                ->action(function (VideoSource $record): void {
                    try {
                        app(TelescopeImportService::class)->retry($record, 'retry', auth()->id());
                        Notification::make()->success()->title('Telescope retry queued')->send();
                    } catch (\Throwable $exception) {
                        Notification::make()->danger()->title('Telescope retry failed')->body($exception->getMessage())->send();
                    }
                }),
            Tables\Actions\Action::make('telescope_destroy')
                ->label('Clear temporary storage')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->visible(fn (VideoSource $record): bool => $this->isTelescopeSource($record)
                    && in_array(data_get($record->metadata, 'telescope_status'), ['ready', 'failed', 'cancelled'], true))
                ->requiresConfirmation()
                ->modalHeading('Clear Teletyde temporary storage?')
                ->modalDescription('This deletes only the local Teletyde working files. A completed remote object is preserved.')
                ->action(function (VideoSource $record): void {
                    try {
                        app(TelescopeImportService::class)->destroy($record);
                        Notification::make()->success()->title('Telescope temporary storage cleared')->send();
                    } catch (\Throwable $exception) {
                        Notification::make()->danger()->title('Could not clear Telescope storage')->body($exception->getMessage())->send();
                    }
                }),
        ];
    }
}
