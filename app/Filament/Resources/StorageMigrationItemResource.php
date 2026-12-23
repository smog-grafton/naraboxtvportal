<?php

namespace App\Filament\Resources;

use App\Filament\Resources\StorageMigrationItemResource\Pages;
use App\Jobs\MigrateLaravelAsset;
use App\Models\StorageMigrationItem;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Number;

class StorageMigrationItemResource extends Resource
{
    protected static ?string $model = StorageMigrationItem::class;

    protected static ?string $navigationIcon = 'heroicon-o-cloud-arrow-up';

    protected static ?string $navigationGroup = 'System';

    protected static ?string $navigationLabel = 'Storage Migration';

    protected static ?int $navigationSort = 91;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Forms\Form $form): Forms\Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('source_path')->label('File')->searchable()->copyable()->limit(60),
                Tables\Columns\TextColumn::make('category')->badge()->sortable(),
                Tables\Columns\TextColumn::make('visibility')->badge(),
                Tables\Columns\TextColumn::make('file_size')->label('Size')->formatStateUsing(fn ($state): string => Number::fileSize((int) $state))->sortable(),
                Tables\Columns\TextColumn::make('source_disk')->label('Source')->toggleable(),
                Tables\Columns\TextColumn::make('destination_target_key')->label('Storage target')->badge()->toggleable(),
                Tables\Columns\TextColumn::make('destination_disk')->label('Destination')->toggleable(),
                Tables\Columns\TextColumn::make('status')->badge()->sortable(),
                Tables\Columns\TextColumn::make('verification_status')->label('Verified')->badge(),
                Tables\Columns\TextColumn::make('attempts')->sortable(),
                Tables\Columns\TextColumn::make('last_error')->label('Error')->limit(50)->tooltip(fn (StorageMigrationItem $record): ?string => $record->last_error),
                Tables\Columns\TextColumn::make('verified_at')->dateTime()->toggleable(),
                Tables\Columns\TextColumn::make('run.id')->label('Run')->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('category')->options(collect(config('storage_migration.categories'))->keys()->mapWithKeys(fn (string $category) => [$category => $category])->all()),
                Tables\Filters\SelectFilter::make('status')->options(array_combine([
                    StorageMigrationItem::PENDING, StorageMigrationItem::MIGRATING, StorageMigrationItem::MIGRATED,
                    StorageMigrationItem::VERIFIED, StorageMigrationItem::FAILED, StorageMigrationItem::SKIPPED,
                ], [
                    'Pending', 'Migrating', 'Migrated', 'Verified', 'Failed', 'Skipped',
                ])),
                Tables\Filters\SelectFilter::make('storage_migration_run_id')->label('Migration run')
                    ->relationship('run', 'id'),
            ])
            ->actions([
                Tables\Actions\Action::make('retry')
                    ->visible(fn (StorageMigrationItem $record): bool => in_array($record->status, [StorageMigrationItem::FAILED, StorageMigrationItem::PENDING], true))
                    ->requiresConfirmation()
                    ->action(function (StorageMigrationItem $record): void {
                        app(\App\Services\Storage\LaravelAssetMigrationService::class)->queueItem($record);
                        Notification::make()->success()->title('Migration item queued')->send();
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('queueSelected')
                    ->label('Queue selected')
                    ->requiresConfirmation()
                    ->action(function ($records): void {
                        $records->take(max(1, min(100, (int) config('storage_migration.batch_size', 20))))->each(function (StorageMigrationItem $record): void {
                            if (in_array($record->status, [StorageMigrationItem::PENDING, StorageMigrationItem::FAILED], true)) {
                                app(\App\Services\Storage\LaravelAssetMigrationService::class)->queueItem($record);
                            }
                        });
                    }),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListStorageMigrationItems::route('/')];
    }
}
