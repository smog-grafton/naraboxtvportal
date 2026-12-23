<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MovieResource\Pages;
use App\Models\Actor;
use App\Models\Country;
use App\Models\Movie;
use App\Services\CreatorContentWorkflowService;
use App\Services\MediaSourceMigrationFilterService;
use App\Filament\Support\TitleQuickCreate;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class MovieResource extends Resource
{
    protected static ?string $model = Movie::class;

    protected static ?string $navigationIcon = 'heroicon-o-film';

    protected static ?string $navigationLabel = 'Movies';

    protected static ?string $modelLabel = 'Movie';

    protected static ?string $pluralModelLabel = 'Movies';

    protected static ?string $navigationGroup = 'Content Management';

    protected static ?int $navigationSort = 1;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                TitleQuickCreate::section('movie'),

                Forms\Components\Section::make('Basic Information')
                    ->schema([
                        Forms\Components\TextInput::make('title')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('slug')
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        Forms\Components\Textarea::make('description')
                            ->required()
                            ->rows(3),
                        Forms\Components\Select::make('category_id')
                            ->label('Category')
                            ->relationship('category', 'name')
                            ->required(),
                        Forms\Components\Hidden::make('media_type')
                            ->default('MOVIE'),
                    ])->columns(2),

                Forms\Components\Section::make('Media')
                    ->schema([
                        \App\Filament\Forms\PublicMediaUpload::make('thumbnail')
                            ->label('Thumbnail (Upload)')
                            ->image()
                            ->directory('thumbnails')
                            ->maxSize(5120) // 5MB
                            ->helperText('Upload thumbnail image file'),
                        Forms\Components\TextInput::make('thumbnail_url')
                            ->label('Thumbnail URL (Alternative)')
                            ->url()
                            ->maxLength(255)
                            ->helperText('Or use URL instead of upload (e.g., from TMDB)'),
                        \App\Filament\Forms\PublicMediaUpload::make('backdrop')
                            ->label('Backdrop (Upload)')
                            ->image()
                            ->directory('backdrops')
                            ->maxSize(10240) // 10MB
                            ->helperText('Upload backdrop image file'),
                        Forms\Components\TextInput::make('backdrop_url')
                            ->label('Backdrop URL (Alternative)')
                            ->url()
                            ->maxLength(255)
                            ->helperText('Or use URL instead of upload (e.g., from TMDB)'),
                        ...\App\Filament\Support\TitleLogoActions::formFields(),
                        Forms\Components\TextInput::make('video_url')
                            ->label('Video URL (Fallback)')
                            ->url()
                            ->maxLength(255)
                            ->helperText('Legacy fallback URL. Primary video sources are managed in Video Sources section below.'),
                        Forms\Components\TextInput::make('duration')
                            ->label('Duration')
                            ->maxLength(50)
                            ->helperText('e.g., 2h 15m, 45m'),
                    ])->columns(2),

                Forms\Components\Section::make('Details')
                    ->schema([
                        Forms\Components\Select::make('vj_id')
                            ->label('VJ (Translator)')
                            ->relationship('vj', 'name')
                            ->searchable()
                            ->hiddenOn('create'),
                        Forms\Components\Select::make('media_library_id')
                            ->label('Media Library / Studio')
                            ->relationship('mediaLibrary', 'name')
                            ->searchable()
                            ->nullable()
                            ->helperText('Assign this movie to a Media Library creator.'),
                        Forms\Components\Select::make('genres')
                            ->multiple()
                            ->relationship('genres', 'name')
                            ->preload()
                            ->searchable(),
                        Forms\Components\TextInput::make('rating')
                            ->numeric()
                            ->step(0.1)
                            ->minValue(0)
                            ->maxValue(10),
                        Forms\Components\DatePicker::make('release_date')
                            // TMDB titles with an unknown date stay unset rather
                            // than getting an invented one; manual titles need it.
                            ->required(fn (Forms\Get $get): bool => blank($get('tmdb_id')))
                            ->helperText(fn (Forms\Get $get): ?string => filled($get('tmdb_id')) && blank($get('release_date')) ? 'TMDB has no release date for this title.' : null),
                        Forms\Components\TextInput::make('trending_score')
                            ->numeric()
                            ->default(0),
                    ])->columns(2),

                Forms\Components\Section::make('Access & Pricing')
                    ->schema([
                        Forms\Components\Toggle::make('is_free')
                            ->label('Free Access')
                            ->helperText('Content can be accessed without account')
                            ->default(false)
                            ->live()
                            ->afterStateUpdated(function ($state, Forms\Set $set) {
                                // If free is enabled, disable premium
                                if ($state) {
                                    $set('is_premium', false);
                                }
                            }),
                        Forms\Components\Toggle::make('is_premium')
                            ->label('Premium Access (Subscription Required)')
                            ->helperText('Content requires active subscription')
                            ->default(false)
                            ->live()
                            ->afterStateUpdated(function ($state, Forms\Set $set) {
                                // If premium is enabled, disable free
                                if ($state) {
                                    $set('is_free', false);
                                }
                            }),
                        Forms\Components\TextInput::make('price_rent')
                            ->label('Rent Price (UGX)')
                            ->numeric()
                            ->minValue(0)
                            ->helperText('Leave empty if rent is not available')
                            ->visible(fn (Forms\Get $get) => ! $get('is_free')),
                        Forms\Components\TextInput::make('price_buy')
                            ->label('Buy Price (UGX)')
                            ->numeric()
                            ->minValue(0)
                            ->helperText('Leave empty if buy is not available')
                            ->visible(fn (Forms\Get $get) => ! $get('is_free')),
                    ])->columns(2),

                Forms\Components\Section::make('Homepage Featuring')
                    ->schema([
                        Forms\Components\Toggle::make('is_featured')
                            ->label('Featured on Home Page')
                            ->helperText('Show this movie in the Featured section on the homepage')
                            ->live(),
                        Forms\Components\TextInput::make('featured_order')
                            ->label('Featured Order')
                            ->numeric()
                            ->default(0)
                            ->visible(fn (Forms\Get $get) => $get('is_featured'))
                            ->helperText('Lower numbers appear first among featured movies'),
                    ])->columns(2),

                Forms\Components\Section::make('Views & Analytics')
                    ->schema([
                        Forms\Components\TextInput::make('manual_views')
                            ->label('Manual Views (Fake Views)')
                            ->helperText('Add fake views to boost trending score. Total views = views_count + manual_views')
                            ->numeric()
                            ->default(0)
                            ->minValue(0),
                        Forms\Components\Placeholder::make('views_count')
                            ->label('Actual Views Count')
                            ->content(fn ($record) => $record ? number_format($record->views_count ?? 0) : '0'),
                        Forms\Components\Placeholder::make('total_views')
                            ->label('Total Views (Actual + Manual)')
                            ->content(fn ($record) => $record ? number_format(($record->views_count ?? 0) + ($record->manual_views ?? 0)) : '0'),
                    ])->columns(3),

                Forms\Components\Section::make('Actors & Cast')
                    ->schema([
                        Forms\Components\Select::make('actors')
                            ->multiple()
                            ->relationship('actors', 'name')
                            ->preload()
                            ->searchable()
                            ->reactive()
                            ->helperText('Select actors/actresses for this movie/series')
                            ->createOptionForm([
                                Forms\Components\TextInput::make('name')->required(),
                                Forms\Components\TextInput::make('image')->url(),
                                Forms\Components\TextInput::make('role'),
                                Forms\Components\Textarea::make('bio'),
                            ]),
                    ]),

                Forms\Components\Section::make('Additional Information')
                    ->schema([
                        Forms\Components\TextInput::make('certificate')
                            ->label('Certificate/Rating')
                            ->maxLength(255)
                            ->helperText('e.g., PG-13, R, 18+'),
                        Forms\Components\TextInput::make('country')
                            ->maxLength(255),
                        Forms\Components\TextInput::make('original_language')
                            ->label('Original Language')
                            ->maxLength(255),
                        Forms\Components\TextInput::make('language')
                            ->maxLength(255),
                    ])->columns(2),

                Forms\Components\Section::make('Catalogue & iOS eligibility')
                    ->description('Origin is independent of VJ and language. Restricted iOS mode only shows explicitly approved titles from allowed origin countries.')
                    ->schema([
                        Forms\Components\Select::make('metadata_source')
                            ->label('Content source')
                            ->options(['tmdb' => 'TMDB', 'manual' => 'Manual'])
                            ->required()
                            ->live()
                            ->afterStateUpdated(function ($state, Forms\Get $get, Forms\Set $set): void {
                                if ($state === 'manual' && blank($get('origin_country_code'))) {
                                    $set('origin_country_code', 'UG');
                                }
                            })
                            ->default('tmdb'),
                        Forms\Components\Select::make('origin_country_code')
                            ->label('Origin country')
                            ->options(fn () => Country::query()->where('is_active', true)->orderBy('name')->pluck('name', 'code')->all())
                            ->searchable(),
                        Forms\Components\Select::make('production_country_codes')
                            ->label('Production countries')
                            ->multiple()
                            ->options(fn () => Country::query()->where('is_active', true)->orderBy('name')->pluck('name', 'code')->all())
                            ->searchable(),
                        Forms\Components\Select::make('productionCompanies')
                            ->label('Production companies')
                            ->multiple()
                            ->relationship('productionCompanies', 'name')
                            ->searchable()
                            ->preload(),
                        Forms\Components\Select::make('catalogCollections')
                            ->label('Catalogue collections')
                            ->multiple()
                            ->relationship('catalogCollections', 'name')
                            ->searchable()
                            ->preload(),
                        Forms\Components\Select::make('ios_eligibility')
                            ->label('iOS eligibility')
                            ->options(['pending' => 'Pending review', 'approved' => 'Eligible', 'ineligible' => 'Not eligible'])
                            ->required()
                            ->default('pending'),
                    ])->columns(2),

                Forms\Components\Section::make('Download Settings')
                    ->schema([
                        Forms\Components\Toggle::make('download_enabled')
                            ->label('Enable Downloads')
                            ->default(true)
                            ->helperText('Allow users to download this movie'),
                    ]),

                Forms\Components\Section::make('Compliance / Visibility')
                    ->schema([
                        Forms\Components\Select::make('content_status')
                            ->label('Content Status')
                            ->options([
                                'draft' => 'Draft',
                                'processing' => 'Processing',
                                'published' => 'Published',
                                'unlisted' => 'Unlisted',
                                'suspended' => 'Suspended',
                                'dmca_removed' => 'DMCA Removed',
                            ])
                            ->default('published')
                            ->helperText('DMCA Removed disables playback and downloads while keeping the page visible with a notice.'),
                    ]),

                Forms\Components\Section::make('Push Notification on Save')
                    ->schema([
                        Forms\Components\Toggle::make('send_push_on_save')
                            ->label('Send push notification after save')
                            ->default(false),
                        Forms\Components\TextInput::make('push_title')
                            ->label('Notification title')
                            ->maxLength(255)
                            ->helperText('Defaults to movie title if left empty.'),
                        Forms\Components\TextInput::make('push_body')
                            ->label('Notification body')
                            ->maxLength(255)
                            ->helperText('Short message to show in the notification.'),
                        Forms\Components\TextInput::make('push_image_url')
                            ->label('Notification image URL')
                            ->url()
                            ->maxLength(1024)
                            ->helperText('Optional image to show in the notification.'),
                        Forms\Components\Select::make('push_target_platform')
                            ->label('Target platform')
                            ->options([
                                'all' => 'All platforms',
                                'android' => 'Android',
                                'ios' => 'iOS',
                                'web' => 'Web',
                            ])
                            ->default('all'),
                    ])->columns(2),
                Forms\Components\Section::make('Email & Inbox Notification on Save')
                    ->schema([
                        Forms\Components\Toggle::make('send_email_on_save')
                            ->label('Send email campaign after save')
                            ->default(false),
                        Forms\Components\Select::make('email_audience_type')
                            ->options([
                                'selected_users' => 'All registered users',
                                'active_subscribers' => 'Active subscribers',
                                'inactive_watchers' => 'Inactive watchers',
                            ])
                            ->default('selected_users'),
                        Forms\Components\Toggle::make('email_marketing_only')
                            ->label('Only users opted into marketing')
                            ->default(true),
                        Forms\Components\TextInput::make('email_subject_override')
                            ->maxLength(255)
                            ->helperText('Optional campaign title override.'),
                    ])->columns(2),

                Forms\Components\Toggle::make('is_active')
                    ->label(fn (string $operation) => $operation === 'create' ? 'Publish when playable' : 'Active')
                    ->visible(fn ($record) => ! \App\Services\ContentAutoActivationService::managesInitialPublication($record))
                    ->default(true),
                Forms\Components\Toggle::make('keep_publication_intent')
                    ->label('Publish when playable')
                    ->formatStateUsing(fn ($record) => $record?->publication_status === 'awaiting_source')
                    ->visible(fn ($record) => \App\Services\ContentAutoActivationService::managesInitialPublication($record)),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('ID')
                    ->sortable()
                    ->copyable()
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $search = trim($search);

                        return ctype_digit($search)
                            ? $query->whereKey((int) $search)
                            : $query->whereRaw('1 = 0');
                    }),
                \App\Filament\Forms\PublicMediaColumn::make('thumbnail')
                    ->label('Poster')
                    ->size(50),
                \App\Filament\Support\TitleLogoActions::tableColumn(),
                Tables\Columns\TextColumn::make('title')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('category.name')
                    ->label('Category')
                    ->sortable(),
                Tables\Columns\TextColumn::make('metadata_source')->label('Source')->badge()->toggleable(),
                Tables\Columns\TextColumn::make('origin_country_code')->label('Origin')->badge()->toggleable(),
                Tables\Columns\TextColumn::make('ios_eligibility')->label('iOS')->badge()->toggleable(),
                Tables\Columns\TextColumn::make('vj.name')
                    ->label('VJ')
                    ->sortable(),
                Tables\Columns\TextColumn::make('rating')
                    ->sortable()
                    ->badge()
                    ->color(fn ($state) => $state >= 8 ? 'success' : ($state >= 6 ? 'warning' : 'danger')),
                Tables\Columns\IconColumn::make('is_featured')
                    ->label('Hero')
                    ->boolean(),
                Tables\Columns\IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
                Tables\Columns\TextColumn::make('content_status')
                    ->label('Status')
                    ->badge()
                    ->sortable(),
                Tables\Columns\TextColumn::make('submission_origin')->badge()->toggleable(),
                Tables\Columns\TextColumn::make('processing_status')->badge()->toggleable(),
                Tables\Columns\TextColumn::make('editorial_status')->badge()->toggleable(),
                Tables\Columns\TextColumn::make('publication_status')->badge()->toggleable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                \App\Filament\Support\TitleLogoActions::tableFilter(),
                Tables\Filters\SelectFilter::make('source_migration')
                    ->label('Video Source Migration')
                    ->options(MediaSourceMigrationFilterService::options())
                    ->query(fn (Builder $query, array $data): Builder => app(MediaSourceMigrationFilterService::class)
                        ->applyToMovieOrEpisode($query, $data['value'] ?? null)),
                Tables\Filters\SelectFilter::make('category_id')
                    ->label('Category')
                    ->relationship('category', 'name'),
                Tables\Filters\SelectFilter::make('origin_country_code')
                    ->label('Origin country')
                    ->options(fn () => Country::query()->orderBy('name')->pluck('name', 'code')->all()),
                Tables\Filters\SelectFilter::make('metadata_source')
                    ->label('Content source')
                    ->options(['tmdb' => 'TMDB', 'manual' => 'Manual']),
                Tables\Filters\SelectFilter::make('ios_eligibility')
                    ->label('iOS eligibility')
                    ->options(['pending' => 'Pending review', 'approved' => 'Eligible', 'ineligible' => 'Not eligible']),
                Tables\Filters\SelectFilter::make('production_company')
                    ->label('Production company')
                    ->relationship('productionCompanies', 'name')
                    ->searchable(),
                Tables\Filters\SelectFilter::make('media_library_id')
                    ->label('Media Library')
                    ->relationship('mediaLibrary', 'name')
                    ->searchable(),
                Tables\Filters\SelectFilter::make('publish_status')
                    ->label('Publish Status')
                    ->options([
                        'draft' => 'Draft',
                        'pending_review' => 'Pending Review',
                        'published' => 'Published',
                        'rejected' => 'Rejected',
                    ]),
                Tables\Filters\SelectFilter::make('content_status')
                    ->label('Content Status')
                    ->options([
                        'draft' => 'Draft',
                        'processing' => 'Processing',
                        'published' => 'Published',
                        'unlisted' => 'Unlisted',
                        'suspended' => 'Suspended',
                        'dmca_removed' => 'DMCA Removed',
                    ]),
                Tables\Filters\TernaryFilter::make('is_free')
                    ->label('Free Access'),
                Tables\Filters\TernaryFilter::make('is_premium')
                    ->label('Premium Access'),
                Tables\Filters\TernaryFilter::make('is_featured')
                    ->label('Featured in Hero'),
                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Active'),
            ])
            ->recordUrl(fn (Movie $record) => static::getUrl('view', ['record' => $record]))
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
                \App\Filament\Support\TitleLogoActions::importAction(),
                Tables\Actions\Action::make('approve_creator_submission')
                    ->label('Approve submission')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Movie $record) => in_array($record->editorial_status, ['submitted_for_review', 'under_review'], true))
                    ->action(fn (Movie $record) => app(CreatorContentWorkflowService::class)
                        ->moderate($record, auth()->user(), 'approved')),
                Tables\Actions\Action::make('request_creator_changes')
                    ->label('Request changes')
                    ->icon('heroicon-o-pencil-square')
                    ->color('warning')
                    ->visible(fn (Movie $record) => in_array($record->editorial_status, ['submitted_for_review', 'under_review'], true))
                    ->form([
                        Forms\Components\Textarea::make('creator_message')->required(),
                        Forms\Components\TagsInput::make('requested_changes'),
                        Forms\Components\Textarea::make('internal_notes'),
                    ])
                    ->action(fn (Movie $record, array $data) => app(CreatorContentWorkflowService::class)->moderate(
                        $record,
                        auth()->user(),
                        'changes_requested',
                        $data['creator_message'],
                        $data['internal_notes'] ?? null,
                        $data['requested_changes'] ?? []
                    )),
                Tables\Actions\Action::make('approve_monetization')
                    ->label('Approve monetization')
                    ->icon('heroicon-o-banknotes')
                    ->visible(fn (Movie $record) => $record->monetization_status === 'pending_review' && $record->monetizationSetting)
                    ->action(function (Movie $record): void {
                        $record->monetizationSetting->update([
                            'status' => 'approved',
                            'approved_by' => auth()->id(),
                            'approved_at' => now(),
                        ]);
                        $record->update(['monetization_status' => 'enabled']);
                    }),
                Tables\Actions\Action::make('reassign_creator_owner')
                    ->label('Reassign owner')
                    ->icon('heroicon-o-arrows-right-left')
                    ->form([
                        Forms\Components\Select::make('owner_type')
                            ->options(['vj' => 'VJ', 'media_library' => 'Media library', 'platform' => 'Platform managed'])
                            ->required()
                            ->live(),
                        Forms\Components\Select::make('vj_id')
                            ->options(fn () => \App\Models\VJ::orderBy('name')->pluck('name', 'id'))
                            ->searchable()
                            ->visible(fn (Forms\Get $get) => $get('owner_type') === 'vj')
                            ->required(fn (Forms\Get $get) => $get('owner_type') === 'vj'),
                        Forms\Components\Select::make('media_library_id')
                            ->options(fn () => \App\Models\MediaLibrary::orderBy('name')->pluck('name', 'id'))
                            ->searchable()
                            ->visible(fn (Forms\Get $get) => $get('owner_type') === 'media_library')
                            ->required(fn (Forms\Get $get) => $get('owner_type') === 'media_library'),
                        Forms\Components\Textarea::make('reason')->required(),
                    ])
                    ->action(fn (Movie $record, array $data) => app(CreatorContentWorkflowService::class)->reassignOwner(
                        $record,
                        auth()->user(),
                        $data['owner_type'],
                        $data['owner_type'] === 'vj' ? ($data['vj_id'] ?? null) : ($data['media_library_id'] ?? null),
                        $data['reason']
                    )),
                Tables\Actions\Action::make('mark_dmca_removed')
                    ->label('Mark DMCA Removed')
                    ->icon('heroicon-o-shield-exclamation')
                    ->requiresConfirmation()
                    ->color('danger')
                    ->action(function (Movie $record) {
                        $record->update(['content_status' => 'dmca_removed']);
                        Notification::make()
                            ->title('Content restricted')
                            ->body('Movie marked as DMCA Removed. Playback and downloads are now blocked.')
                            ->success()
                            ->send();
                    }),
                Tables\Actions\Action::make('restore_content')
                    ->label('Restore')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->requiresConfirmation()
                    ->color('success')
                    ->visible(fn (Movie $record) => ($record->content_status ?? 'published') === 'dmca_removed')
                    ->action(function (Movie $record) {
                        $record->update(['content_status' => 'published']);
                        Notification::make()
                            ->title('Content restored')
                            ->body('Movie restored to Published.')
                            ->success()
                            ->send();
                    }),
            ])
            ->bulkActions([
                \App\Filament\Support\TitleLogoActions::bulkImportAction(),
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('mark_ios_eligible')
                        ->label('Mark iOS eligible')
                        ->icon('heroicon-o-device-phone-mobile')
                        ->action(fn ($records) => $records->each->update(['ios_eligibility' => 'approved'])),
                    Tables\Actions\BulkAction::make('remove_ios_eligibility')
                        ->label('Remove iOS eligibility')
                        ->color('warning')
                        ->action(fn ($records) => $records->each->update(['ios_eligibility' => 'ineligible'])),
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * Enforce a maximum of 14 featured movies.
     */
    public static function beforeSave(Model $record): void
    {
        if ($record->is_featured) {
            $count = Movie::where('is_featured', true)
                ->where('id', '!=', $record->id ?? 0)
                ->count();

            if ($count >= 14) {
                $record->is_featured = false;

                Notification::make()
                    ->title('Featured limit reached')
                    ->body('You can only feature up to 14 movies on the homepage. Un-feature another movie first.')
                    ->danger()
                    ->send();
            }
        }
    }

    public static function getRelations(): array
    {
        return [
            \App\Filament\Resources\MovieResource\RelationManagers\VideoSourcesRelationManager::class,
            \App\Filament\Resources\MovieResource\RelationManagers\DownloadSourcesRelationManager::class,
            \App\Filament\Resources\MovieResource\RelationManagers\SubtitlesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMovies::route('/'),
            'create' => Pages\CreateMovie::route('/create'),
            'view' => Pages\ViewMovie::route('/{record}'),
            'edit' => Pages\EditMovie::route('/{record}/edit'),
        ];
    }
}
