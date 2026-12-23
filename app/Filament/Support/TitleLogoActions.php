<?php

namespace App\Filament\Support;

use App\Filament\Forms\PublicMediaColumn;
use App\Filament\Forms\PublicMediaUpload;
use App\Models\Movie;
use App\Models\TVShow;
use App\Services\Catalog\TitleArtworkImporter;
use App\Services\Catalog\TitleLogoImporter;
use Filament\Actions\Action as PageAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Tables;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

/**
 * Title logo and preview-clip controls shared by the movie and TV show
 * resources. Logos are stored on the same public storage target as posters
 * and backdrops (PublicMediaUpload / TmdbService::downloadImage).
 */
final class TitleLogoActions
{
    /** Bulk selections up to this size run during the click and report results. */
    private const RUN_NOW_LIMIT = 15;

    private const MESSAGES = [
        TitleLogoImporter::STORED => 'Logo imported from TMDB.',
        TitleLogoImporter::KEPT => 'This title already has a logo.',
        TitleLogoImporter::NOT_FOUND => 'TMDB has no English or language-neutral logo for this title.',
        TitleLogoImporter::NO_TMDB_ID => 'Add a TMDB ID first, then import the logo.',
        TitleLogoImporter::FAILED => 'The logo could not be downloaded or stored. Try again later.',
        TitleLogoImporter::CHANGED_BY_STAFF => 'Someone changed the logo while it was importing; their logo was kept.',
    ];

    /** Form fields for the Media section. */
    public static function formFields(): array
    {
        return [
            PublicMediaUpload::make('logo')
                ->label('Title logo')
                ->image()
                ->acceptedFileTypes(['image/png', 'image/webp', 'image/svg+xml'])
                ->directory('logos')
                ->maxSize(4096)
                ->hintAction(static::fieldImportAction())
                ->helperText('Transparent PNG/WebP wordmark shown over the backdrop on TV, web and mobile. New and saved titles fetch it from TMDB automatically; "Import from TMDB" fetches it now.'),
            Forms\Components\TextInput::make('preview_url')
                ->label('Preview clip URL')
                ->url()
                ->maxLength(2048)
                ->helperText('Optional short, muted MP4 or HLS clip that plays behind the title on TV.'),
        ];
    }

    public static function tableColumn(): PublicMediaColumn
    {
        return PublicMediaColumn::make('logo')
            ->label('Logo')
            ->height(28)
            ->extraImgAttributes(['style' => 'background:#111;padding:2px 6px;border-radius:4px;object-fit:contain'])
            ->toggleable();
    }

    public static function tableFilter(): Tables\Filters\TernaryFilter
    {
        return Tables\Filters\TernaryFilter::make('has_logo')
            ->label('Title logo')
            ->trueLabel('Has logo')
            ->falseLabel('Missing logo')
            ->queries(
                true: fn (Builder $query) => $query->whereNotNull('logo')->where('logo', '!=', ''),
                false: fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereNull('logo')->orWhere('logo', '')),
            );
    }

    /** "Import from TMDB" next to the logo field (edit form). Updates the field in place. */
    public static function fieldImportAction(): Forms\Components\Actions\Action
    {
        return Forms\Components\Actions\Action::make('importLogoFromTmdb')
            ->label('Import from TMDB')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('primary')
            ->visible(fn (?Model $record) => ($record instanceof Movie || $record instanceof TVShow) && filled($record->tmdb_id))
            ->action(function (?Model $record, Forms\Components\FileUpload $component): void {
                if (! $record instanceof Movie && ! $record instanceof TVShow) {
                    return;
                }
                $replace = filled($record->logo) && ! str_contains((string) $record->logo, 'image.tmdb.org/');
                $result = app(TitleLogoImporter::class)->import($record, replace: $replace);
                if (filled($result['logo'])) {
                    $component->state([(string) Str::uuid() => $result['logo']]);
                }
                static::notify($result['status']);
            });
    }

    /** Edit page header: logo, poster/backdrop copies and trailer, now. */
    public static function editPageAction(callable $record): PageAction
    {
        return PageAction::make('import_artwork')
            ->label('Import logo & trailer')
            ->icon('heroicon-o-sparkles')
            ->color('success')
            ->visible(fn () => filled($record()->tmdb_id))
            ->action(function ($livewire) use ($record): void {
                $title = $record();
                $result = app(TitleArtworkImporter::class)->import($title);
                $title->refresh();
                // Show the stored files in the form without discarding other unsaved edits.
                foreach (['logo', 'thumbnail', 'backdrop'] as $field) {
                    if (filled($title->{$field}) && isset($livewire->data) && is_array($livewire->data)) {
                        $livewire->data[$field] = [(string) Str::uuid() => $title->{$field}];
                    }
                }
                static::notifySummary(1, [$result]);
            });
    }

    /** Row action: import (or replace with) the TMDB logo, and fill artwork and trailer. */
    public static function importAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('import_logo')
            ->label(fn (Movie|TVShow $record) => filled($record->logo) && ! str_contains((string) $record->logo, 'image.tmdb.org/') ? 'Replace logo from TMDB' : 'Import logo & trailer')
            ->icon('heroicon-o-sparkles')
            ->color('success')
            ->visible(fn (Movie|TVShow $record) => filled($record->tmdb_id))
            ->requiresConfirmation(fn (Movie|TVShow $record) => filled($record->logo) && ! str_contains((string) $record->logo, 'image.tmdb.org/'))
            ->modalDescription('This replaces the current logo with the TMDB logo.')
            ->action(function (Movie|TVShow $record, TitleLogoImporter $importer) {
                $replace = filled($record->logo) && ! str_contains((string) $record->logo, 'image.tmdb.org/');
                if ($replace) {
                    $importer->import($record, replace: true);
                }
                static::notifySummary(1, [app(TitleArtworkImporter::class)->import($record)]);
            });
    }

    /**
     * Bulk action for any number of selected titles (filter "Missing logo",
     * select all). Small selections run now; larger ones run right after the
     * page responds, so no queue worker is needed.
     */
    public static function bulkImportAction(): Tables\Actions\BulkAction
    {
        return Tables\Actions\BulkAction::make('import_logos')
            ->label('Import logos & trailers (TMDB)')
            ->icon('heroicon-o-sparkles')
            ->color('success')
            ->action(function (Collection $records, TitleArtworkImporter $importer) {
                $records = $records->filter(fn ($record) => filled($record->tmdb_id))->values();
                if ($records->count() <= self::RUN_NOW_LIMIT) {
                    $results = $records->map(fn ($record) => $importer->import($record))->all();
                    static::notifySummary($records->count(), $results);

                    return;
                }

                $targets = $records->map(fn ($record) => [get_class($record), (int) $record->getKey()])->all();
                app()->terminating(function () use ($targets): void {
                    @set_time_limit(0);
                    ignore_user_abort(true);
                    $importer = app(TitleArtworkImporter::class);
                    foreach ($targets as [$class, $id]) {
                        if ($title = $class::query()->find($id)) {
                            try {
                                $importer->import($title);
                            } catch (\Throwable) {
                                // Keep going; the terminal command retries anything left.
                            }
                            usleep(150_000);
                        }
                    }
                });
                Notification::make()->success()
                    ->title('Importing '.$records->count().' titles')
                    ->body('Logos, artwork and trailers are being fetched now. Refresh this list in a few minutes.')
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /** List-page header: import for every title missing artwork (up to the number you choose). */
    public static function queueBackfillAction(string $type): PageAction
    {
        $model = $type === 'shows' ? TVShow::class : Movie::class;
        $noun = $type === 'shows' ? 'shows' : 'movies';

        return PageAction::make('sync_logos')
            ->label('Import missing logos & trailers')
            ->icon('heroicon-o-sparkles')
            ->color('success')
            ->modalHeading('Import missing logos & trailers')
            ->modalDescription(function () use ($model, $noun): string {
                $logos = TitleArtworkImporter::missingQuery($model, TitleArtworkImporter::ONLY_LOGOS)->count();
                $trailers = TitleArtworkImporter::missingQuery($model, TitleArtworkImporter::ONLY_TRAILERS)->count();

                return "{$logos} {$noun} are missing a logo or artwork and {$trailers} have no trailer. "
                    .'Newest titles go first. Files are stored with the other artwork; logos staff uploaded are never replaced. '
                    .'For the whole catalogue from a terminal: php artisan catalog:import-artwork';
            })
            ->form([
                Forms\Components\TextInput::make('limit')
                    ->label('How many '.$noun)
                    ->numeric()->integer()->minValue(1)->maxValue(1000)->default(200)->required(),
                Forms\Components\Select::make('only')
                    ->label('Import')
                    ->options([
                        TitleArtworkImporter::ONLY_ALL => 'Logos, artwork and trailers',
                        TitleArtworkImporter::ONLY_LOGOS => 'Logos and artwork only',
                        TitleArtworkImporter::ONLY_TRAILERS => 'Trailers only',
                    ])
                    ->default(TitleArtworkImporter::ONLY_ALL)->required(),
            ])
            ->action(function (array $data) use ($type): void {
                $limit = max(1, min(1000, (int) $data['limit']));
                $only = (string) $data['only'];
                // Runs right after this response, in this PHP process: no queue worker needed.
                app()->terminating(function () use ($type, $limit, $only): void {
                    @set_time_limit(0);
                    ignore_user_abort(true);
                    Artisan::call('catalog:import-artwork', ['--type' => $type, '--limit' => $limit, '--only' => $only]);
                });
                Notification::make()->success()
                    ->title('Import started')
                    ->body("Fetching for up to {$limit} titles now. Refresh this list in a few minutes.")
                    ->send();
            });
    }

    /** @param  array<int, array{logo: string, artwork: array<string, string>, trailers: string}>  $results */
    private static function notifySummary(int $count, array $results): void
    {
        $logos = collect($results)->where('logo', TitleLogoImporter::STORED)->count();
        $trailers = collect($results)->filter(fn ($result) => str_starts_with((string) $result['trailers'], 'added_'))->count();
        $artwork = collect($results)->sum(fn ($result) => collect($result['artwork'])->filter(fn ($status) => in_array($status, ['stored', 'linked'], true))->count());
        $missing = collect($results)->filter(fn ($result) => $result['logo'] === TitleLogoImporter::NOT_FOUND)->count();

        $body = collect([
            $logos ? "{$logos} logo".($logos === 1 ? '' : 's') : null,
            $trailers ? "{$trailers} trailer".($trailers === 1 ? '' : 's') : null,
            $artwork ? "{$artwork} poster/backdrop" .($artwork === 1 ? '' : 's') : null,
        ])->filter()->implode(', ');
        $notification = Notification::make()
            ->title($body !== '' ? "Imported {$body}" : 'Nothing new to import')
            ->body(trim(($count > 1 ? "{$count} titles checked. " : '').($missing ? "TMDB has no logo for {$missing}; upload one by hand." : '')) ?: null);
        ($body !== '' ? $notification->success() : $notification->warning())->send();
    }

    private static function notify(string $status): void
    {
        $notification = Notification::make()->title(self::MESSAGES[$status] ?? 'Done.');
        ($status === TitleLogoImporter::STORED ? $notification->success() : ($status === TitleLogoImporter::FAILED ? $notification->danger() : $notification->warning()))->send();
    }
}
