<?php

namespace App\Filament\Support;

use App\Filament\Resources\MovieResource;
use App\Filament\Resources\TVShowResource;
use App\Models\Genre;
use App\Services\ContentCreation\ContentTemplateService;
use App\Services\ContentCreation\DuplicateTitleGuard;
use App\Services\ContentCreation\TemplateSettings;
use App\Services\ContentCreation\TmdbCastResolver;
use App\Services\ContentCreation\TmdbTitleLookup;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * The top-of-form block for fast title creation:
 * template → VJ → TMDB (search or direct ID) → optional first source link,
 * followed by a one-line summary of everything else that will be applied.
 *
 * Template/VJ changes are delegated to the page (see
 * InteractsWithTitleQuickCreate) so defaults are layered in one place.
 * On edit pages only the TMDB lookup is shown; VJ stays in its section.
 */
final class TitleQuickCreate
{
    public const FIRST_SOURCE = [
        'type' => 'first_source.type',
        'quality' => 'first_source.quality',
        'format' => 'first_source.format',
        'storage_target' => 'first_source.storage_target',
        'processing_mode' => 'first_source.processing_mode',
    ];

    /** Form state paths that carry TMDB metadata (owned by TMDB selection). */
    private const TMDB_FIELDS = [
        'title', 'original_title', 'description', 'rating', 'release_date', 'duration', 'certificate', 'country',
        'original_language', 'language', 'origin_country_code', 'production_country_codes',
    ];

    public static function section(string $kind): Forms\Components\Section
    {
        $isMovie = $kind === 'movie';

        return Forms\Components\Section::make(fn (string $operation): string => $operation === 'create' ? 'Quick create' : 'TMDB')
            ->description(fn (string $operation): ?string => $operation === 'create'
                ? 'Choose a template or VJ, pick the TMDB title'.($isMovie ? ', paste the link' : '').' and create. Everything below is filled for you and can still be changed.'
                : null)
            ->schema([
                Forms\Components\Grid::make(2)
                    ->visibleOn('create')
                    ->schema([
                        Forms\Components\Select::make('template_key')
                            ->label('Template')
                            ->placeholder('VJ Junior / Standard …')
                            ->searchable()
                            ->options(fn (Get $get): array => app(ContentTemplateService::class)
                                ->optionsFor($kind, filled($get('vj_id')) ? (int) $get('vj_id') : null))
                            ->getSearchResultsUsing(fn (string $search): array => app(ContentTemplateService::class)
                                ->optionsFor($kind, null, $search))
                            ->getOptionLabelUsing(fn ($value): ?string => app(ContentTemplateService::class)->labelFor($value, $kind))
                            ->live()
                            ->dehydrated(false)
                            ->afterStateUpdated(function (?string $state, $livewire): void {
                                $livewire->quickCreateTemplateSelected($state);
                            }),
                        Forms\Components\Select::make('vj_id')
                            ->label('VJ (translator)')
                            ->relationship('vj', 'name')
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(function ($state, $livewire): void {
                                $livewire->quickCreateVjSelected(filled($state) ? (int) $state : null);
                            }),
                    ]),
                Forms\Components\Placeholder::make('vj_translated_missing')
                    ->hiddenLabel()
                    ->visible(fn (string $operation): bool => $operation === 'create' && TemplateSettings::vjTranslatedCategoryId() === null)
                    ->content(new HtmlString('<span class="text-danger-600 dark:text-danger-400">The “VJ Translated” category (slug <code>vj-translated</code>) does not exist, so no category was preselected. Choose a category below, or create “VJ Translated” under Categories and reload.</span>')),
                Forms\Components\Grid::make(3)->schema([
                    Forms\Components\TextInput::make('tmdb_search')
                        ->label('Search TMDB')
                        ->placeholder($isMovie ? 'Movie title' : 'TV show title')
                        ->live(debounce: 500)
                        ->dehydrated(false)
                        ->afterStateUpdated(function (?string $state, Set $set) use ($kind): void {
                            $query = trim((string) $state);
                            $results = mb_strlen($query) >= 2 ? app(TmdbTitleLookup::class)->search($kind, $query) : [];
                            // Results are stored with the query they answer, so a
                            // late response for an older query is never shown.
                            $set('tmdb_search_results', ['query' => $query, 'results' => $results]);
                            $set('tmdb_selected_result', null);
                        }),
                    Forms\Components\Select::make('tmdb_selected_result')
                        ->label($isMovie ? 'Select movie' : 'Select TV show')
                        ->options(fn (Get $get): array => self::resultOptions($get))
                        ->visible(fn (Get $get): bool => self::resultOptions($get) !== [])
                        ->live()
                        ->dehydrated(false)
                        ->afterStateUpdated(function ($state, Get $get, Set $set, $livewire) use ($kind): void {
                            if (filled($state)) {
                                self::selectTmdb($kind, (int) $state, $get, $set, $livewire);
                            }
                        }),
                    Forms\Components\TextInput::make('tmdb_id')
                        ->label('TMDB ID')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->live(onBlur: true)
                        ->helperText('Or type the TMDB ID directly.')
                        ->afterStateUpdated(function ($state, $old, Get $get, Set $set, $livewire) use ($kind): void {
                            $id = filter_var($state, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                            if ($id !== false && (string) $id !== (string) $old) {
                                self::selectTmdb($kind, $id, $get, $set, $livewire);
                            }
                        }),
                ]),
                Forms\Components\Hidden::make('tmdb_search_results')->dehydrated(false),
                Forms\Components\Placeholder::make('duplicate_notice')
                    ->hiddenLabel()
                    ->content(fn (Get $get, ?Model $record): ?HtmlString => self::duplicateNotice($kind, $get, $record))
                    ->visible(fn (Get $get, ?Model $record): bool => self::duplicateNotice($kind, $get, $record) !== null),

                Forms\Components\TextInput::make('first_source.link')
                    ->label(fn (Get $get): string => match ($get('first_source.type')) {
                        'telescope_remote_url' => 'Remote video URL (optional)',
                        'url' => 'Playable video URL (optional)',
                        default => 'Telegram message link (optional)',
                    })
                    ->placeholder(fn (Get $get): string => $get('first_source.type') === 'telescope'
                        ? 'https://t.me/c/1234567890/45'
                        : 'https://…')
                    ->helperText('Leave blank to create only the title. A pasted link creates the video source and starts the import after saving.')
                    ->maxLength(2048)
                    ->live(onBlur: true)
                    ->visible(fn (string $operation): bool => $isMovie && $operation === 'create'),
                Forms\Components\Section::make($isMovie ? 'Video source settings' : 'Episode source defaults')
                    ->description($isMovie ? null : 'Saved on the show and used when adding episode links; no video is created now.')
                    ->schema(SourceSettingsFields::make(self::FIRST_SOURCE, $isMovie ? 'first_source.link' : null))
                    ->columns(3)
                    ->collapsible()
                    ->collapsed()
                    ->compact()
                    ->visibleOn('create'),
                Forms\Components\Placeholder::make('creation_summary')
                    ->label('Will be created with')
                    ->visibleOn('create')
                    ->content(fn (Get $get): string => TemplateSettings::summary(self::settingsFrom($get, $kind), $kind)),
                Forms\Components\Hidden::make('template_applied')->dehydrated(false),
                Forms\Components\Hidden::make('submission_key')->dehydrated(false),
            ])
            ->collapsible();
    }

    /**
     * Read the allowlisted settings out of the current form state.
     *
     * @return array<string, mixed>
     */
    public static function settingsFrom(Get $get, string $kind): array
    {
        $settings = [];
        foreach (TemplateSettings::formPaths($kind) as $key => $path) {
            $settings[$key] = $get($path);
        }

        return $settings;
    }

    /** @return array<int|string, string> */
    private static function resultOptions(Get $get): array
    {
        $stored = $get('tmdb_search_results');
        if (! is_array($stored) || ($stored['query'] ?? null) !== trim((string) $get('tmdb_search'))) {
            return [];
        }

        $options = [];
        foreach ((array) ($stored['results'] ?? []) as $result) {
            if (is_array($result) && (int) ($result['id'] ?? 0) > 0) {
                $options[(int) $result['id']] = TmdbTitleLookup::optionLabel($result);
            }
        }

        return $options;
    }

    /**
     * Fill TMDB-owned metadata from one validated, cached fetch. Template
     * settings are never touched here, so the order of TMDB and template
     * selection does not matter. Artwork is linked now and stored by the
     * background enrichment; actor portraits are not downloaded here.
     */
    public static function selectTmdb(string $kind, int $tmdbId, Get $get, Set $set, $livewire = null): void
    {
        $data = app(TmdbTitleLookup::class)->formatted($kind, $tmdbId);
        if ($data === null) {
            Notification::make()->warning()->title('TMDB title not found')
                ->body('TMDB did not return '.($kind === 'tv' ? 'TV show' : 'movie').' #'.$tmdbId.'. Check the ID or try again.')
                ->send();

            return;
        }

        $set('tmdb_id', (int) $data['tmdb_id']);
        foreach (self::TMDB_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field];
                if ($field === 'production_country_codes') {
                    $value = array_values(array_filter((array) $value));
                }
                $set($field, $value === '' ? null : $value);
            }
        }
        $set('metadata_source', 'tmdb');

        // Artwork: keep staff uploads; otherwise link TMDB artwork now.
        foreach (['thumbnail' => 'thumbnail_url', 'backdrop' => 'backdrop_url'] as $upload => $urlField) {
            if (blank($get($upload)) && filled($data[$upload] ?? null)) {
                $set($urlField, $data[$upload]);
            }
        }

        $genreIds = [];
        foreach ((array) ($data['genres'] ?? []) as $name) {
            if (filled($name)) {
                $genreIds[] = Genre::query()->firstOrCreate(['name' => (string) $name])->id;
            }
        }
        $set('genres', array_values(array_unique($genreIds)));
        $set('actors', app(TmdbCastResolver::class)->resolve((array) ($data['cast'] ?? [])));

        if (is_object($livewire) && method_exists($livewire, 'quickCreateTmdbSelected')) {
            $livewire->quickCreateTmdbSelected((int) $data['tmdb_id']);
        }
    }

    private static function duplicateNotice(string $kind, Get $get, ?Model $record): ?HtmlString
    {
        $guard = app(DuplicateTitleGuard::class);
        $tmdbId = $get('tmdb_id');
        $vjId = $get('vj_id');
        $ignore = $record?->getKey();

        if ($existing = $guard->find($kind, $tmdbId, $vjId, $ignore)) {
            return new HtmlString('<div class="rounded-lg bg-danger-50 p-3 text-sm text-danger-700 dark:bg-danger-400/10 dark:text-danger-400">'
                .'This TMDB title already exists for this VJ: '.self::link($kind, $existing).'. Open it instead of creating a duplicate.</div>');
        }

        $similar = $guard->uncertainMatches($kind, $get('title'), $get('release_date'), $vjId, $tmdbId, $ignore);
        if ($similar->isNotEmpty()) {
            return new HtmlString('<div class="rounded-lg bg-warning-50 p-3 text-sm text-warning-700 dark:bg-warning-400/10 dark:text-warning-400">'
                .'Possible match for this VJ (same title and year, different or no TMDB ID): '
                .$similar->map(fn (Model $title) => self::link($kind, $title))->implode(', ')
                .'. Check before creating; titles are never merged automatically.</div>');
        }

        return null;
    }

    public static function link(string $kind, Model $title): string
    {
        $resource = $kind === 'tv' ? TVShowResource::class : MovieResource::class;
        $year = TmdbTitleLookup::year($title->release_date);

        return '<a class="font-semibold underline" href="'.e($resource::getUrl('edit', ['record' => $title])).'">'
            .e($title->title).($year ? ' ('.$year.')' : '').' #'.$title->getKey().'</a>';
    }
}
