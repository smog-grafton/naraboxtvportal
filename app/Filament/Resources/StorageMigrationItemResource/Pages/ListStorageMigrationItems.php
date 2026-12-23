<?php

namespace App\Filament\Resources\StorageMigrationItemResource\Pages;

use App\Filament\Resources\StorageMigrationItemResource;
use App\Filament\Widgets\StorageMigrationOverviewWidget;
use App\Models\StorageMigrationRun;
use App\Services\Storage\LaravelAssetMigrationService;
use App\Services\Storage\StorageTargetRegistry;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListStorageMigrationItems extends ListRecords
{
    protected static string $resource = StorageMigrationItemResource::class;

    protected function getHeaderWidgets(): array
    {
        return [StorageMigrationOverviewWidget::class];
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('scan')
                ->label('Scan Laravel assets')
                ->icon('heroicon-o-magnifying-glass')
                ->modalDescription('Scans storage/app/public, records every file, and excludes NBX/Teletyde videos. It does not upload or delete files.')
                ->form([
                    Forms\Components\Select::make('public_target_key')
                        ->label('Public asset destination')
                        ->required(fn (Forms\Get $get): bool => $this->needsTargetForVisibility((array) ($get('categories') ?? []), 'public'))
                        ->options(fn (): array => app(StorageTargetRegistry::class)->migrationSelectOptions())
                        ->default(fn (): ?string => config('storage_migration.default_public_target_key'))
                        ->helperText('Choose the real Contabo, R2, or managed bucket. This exact target is saved with every public asset.'),
                    Forms\Components\Select::make('private_target_key')
                        ->label('Private asset destination')
                        ->required(fn (Forms\Get $get): bool => $this->needsTargetForVisibility((array) ($get('categories') ?? []), 'private'))
                        ->options(fn (): array => app(StorageTargetRegistry::class)->migrationSelectOptions())
                        ->default(fn (): ?string => config('storage_migration.default_private_target_key'))
                        ->helperText('Used for creator applications and payment proofs. Choose a target with appropriate access controls.'),
                    Forms\Components\CheckboxList::make('categories')
                        ->options(collect(config('storage_migration.categories'))->keys()->mapWithKeys(fn (string $category) => [$category => ucfirst(str_replace('-', ' ', $category))])->all())
                        ->columns(2),
                    Forms\Components\Toggle::make('dry_run')->label('Dry run (audit only)')->default(true),
                    Forms\Components\Toggle::make('verify')->label('Verify destination after upload')->default(true),
                    Forms\Components\Toggle::make('delete_local_source')->label('Delete local source after verified upload')->default(false)
                        ->helperText('Disabled by default. Never enables deletion during a dry run.'),
                ])
                ->action(function (array $data): void {
                    $run = app(LaravelAssetMigrationService::class)->scan(
                        actorId: auth()->id(),
                        categories: $data['categories'] ?? [],
                        dryRun: (bool) ($data['dry_run'] ?? true),
                        verify: (bool) ($data['verify'] ?? true),
                        deleteLocalSource: (bool) ($data['delete_local_source'] ?? false),
                        publicTargetKey: (string) $data['public_target_key'],
                        privateTargetKey: (string) $data['private_target_key'],
                    );
                    Notification::make()->success()->title("Scan #{$run->id} completed")->body("{$run->total_files} files discovered; {$run->eligible_files} eligible; {$run->skipped_files} skipped.")->send();
                }),
            Actions\Action::make('queue')
                ->label('Queue migration')
                ->icon('heroicon-o-cloud-arrow-up')
                ->requiresConfirmation()
                ->modalDescription('Queues small resumable jobs. This request never copies files itself.')
                ->form([
                    Forms\Components\Select::make('run_id')->label('Reviewed scan')->required()
                        ->options(fn () => StorageMigrationRun::query()->where('status', '!=', 'dry_run')->latest('id')->limit(30)->get()->mapWithKeys(fn (StorageMigrationRun $run) => [$run->id => "#{$run->id} · {$run->eligible_files} eligible · {$run->status}"])->all()),
                ])
                ->action(function (array $data): void {
                    $run = StorageMigrationRun::query()->findOrFail((int) $data['run_id']);
                    app(LaravelAssetMigrationService::class)->queue($run);
                    Notification::make()->success()->title("Migration run #{$run->id} queued")->send();
                }),
            Actions\Action::make('move_now')
                ->label('Move files now')
                ->icon('heroicon-o-bolt')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Move a small reviewed batch now')
                ->modalDescription('Streams and verifies this small Laravel-asset batch in the current request. It never sends videos through Laravel and keeps local originals unless the reviewed scan explicitly enabled deletion after verification.')
                ->form([
                    Forms\Components\Select::make('run_id')->label('Reviewed scan')->required()
                        ->options(fn () => StorageMigrationRun::query()
                            ->whereIn('status', ['scanned', 'running', 'completed_with_failures'])
                            ->latest('id')
                            ->limit(30)
                            ->get()
                            ->mapWithKeys(fn (StorageMigrationRun $run) => [$run->id => "#{$run->id} · {$run->eligible_files} eligible · {$run->status}"])
                            ->all()),
                    Forms\Components\TextInput::make('file_count')
                        ->label('Files to move now')
                        ->numeric()
                        ->integer()
                        ->required()
                        ->minValue(1)
                        ->maxValue(fn (): int => max(1, (int) config('storage_migration.direct_max_files', 100)))
                        ->default(fn (): int => min(25, max(1, (int) config('storage_migration.direct_max_files', 100))))
                        ->helperText(fn (): string => 'Moves the next pending files immediately. Maximum '.max(1, (int) config('storage_migration.direct_max_files', 100)).' files / '.number_format(max(1, (int) config('storage_migration.direct_max_bytes', 536_870_912)) / 1024 / 1024).' MB per click.'),
                ])
                ->action(function (array $data): void {
                    $run = StorageMigrationRun::query()->findOrFail((int) $data['run_id']);
                    $requestedFileCount = (int) $data['file_count'];
                    $run = app(LaravelAssetMigrationService::class)->migrateNow($run, $requestedFileCount);

                    if ($run->failed_files > 0) {
                        Notification::make()->warning()->title("Move run #{$run->id} finished with failures")
                            ->body("Immediate batch requested: {$requestedFileCount}. Overall run: {$run->successful_files} verified; {$run->failed_files} failed. Review the error column before retrying.")
                            ->send();

                        return;
                    }

                    Notification::make()->success()->title("Move run #{$run->id} finished now")
                        ->body("Immediate batch requested: {$requestedFileCount}. Overall run: {$run->successful_files} file(s) verified without waiting for the queue.")
                        ->send();
                }),
            Actions\Action::make('health')
                ->label('Test object storage')
                ->icon('heroicon-o-heart')
                ->form([
                    Forms\Components\Select::make('target_key')
                        ->label('Storage target')
                        ->required()
                        ->options(fn (): array => app(StorageTargetRegistry::class)->migrationSelectOptions())
                        ->helperText('Shows the same targets used by Movie and Episode video sources.'),
                ])
                ->action(function (array $data): void {
                    $result = app(LaravelAssetMigrationService::class)->healthCheck((string) $data['target_key']);
                    Notification::make()->title($result['ok'] ? 'Storage healthy' : 'Storage test failed')
                        ->body($result['message'])->{$result['ok'] ? 'success' : 'danger'}()->send();
                }),
        ];
    }

    /** @param array<int, string> $categories */
    private function needsTargetForVisibility(array $categories, string $visibility): bool
    {
        $configured = (array) config('storage_migration.categories', []);

        // No category selection means scan everything, including this
        // visibility. An explicit subset only requires its matching target.
        if ($categories === []) {
            return true;
        }

        return collect($categories)->contains(
            fn (string $category): bool => ($configured[$category]['visibility'] ?? 'public') === $visibility
        );
    }
}
