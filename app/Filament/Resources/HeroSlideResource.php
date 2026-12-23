<?php

namespace App\Filament\Resources;

use App\Filament\Resources\HeroSlideResource\Pages;
use App\Models\HeroSlide;
use App\Models\Movie;
use App\Models\TVShow;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Curated hero slides for every client (web, mobile, TV). A slide features a
 * movie or a TV show for HeroSlide::FEATURE_DAYS by default; once it expires the
 * hero fills itself with the newest and trending titles.
 */
class HeroSlideResource extends Resource
{
    protected static ?string $model = HeroSlide::class;

    protected static ?string $navigationIcon = 'heroicon-o-photo';
    protected static ?string $navigationLabel = 'Hero Slides';
    protected static ?string $modelLabel = 'Hero Slide';
    protected static ?string $pluralModelLabel = 'Hero Slides';
    protected static ?string $navigationGroup = 'Content Management';
    protected static ?int $navigationSort = 6;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Featured title')
                    ->description('Pick the movie or TV show to feature. Series translated by a VJ live under TV show.')
                    ->schema([
                        Forms\Components\ToggleButtons::make('content_type')
                            ->label('Type')
                            ->options(['movie' => 'Movie', 'tv_show' => 'TV show'])
                            ->icons(['movie' => 'heroicon-o-film', 'tv_show' => 'heroicon-o-tv'])
                            ->inline()
                            ->default('movie')
                            ->live()
                            ->dehydrated(false)
                            ->afterStateHydrated(fn (Forms\Components\ToggleButtons $component, ?HeroSlide $record) => $component->state($record?->tv_show_id ? 'tv_show' : 'movie'))
                            ->afterStateUpdated(function (Set $set) {
                                $set('media_id', null);
                                $set('tv_show_id', null);
                            }),
                        Forms\Components\Select::make('media_id')
                            ->label('Movie')
                            ->relationship('movie', 'title', fn (Builder $query) => $query
                                ->where(fn (Builder $query) => $query->whereNull('media_type')->orWhereRaw("UPPER(media_type) NOT IN ('SERIES', 'TV_SHOW', 'TVSHOW')")))
                            ->searchable()
                            ->visible(fn (Get $get) => $get('content_type') !== 'tv_show')
                            ->dehydratedWhenHidden()
                            ->required(fn (Get $get) => $get('content_type') !== 'tv_show')
                            ->unique(ignoreRecord: true)
                            ->validationMessages(['unique' => 'This movie already has a hero slide. Edit that slide or feature it again.']),
                        Forms\Components\Select::make('tv_show_id')
                            ->label('TV show')
                            ->relationship('tvShow', 'title')
                            ->searchable()
                            ->visible(fn (Get $get) => $get('content_type') === 'tv_show')
                            ->dehydratedWhenHidden()
                            ->required(fn (Get $get) => $get('content_type') === 'tv_show')
                            ->unique(ignoreRecord: true)
                            ->validationMessages(['unique' => 'This show already has a hero slide. Edit that slide or feature it again.']),
                    ])->columns(1),
                Forms\Components\Section::make('Schedule')
                    ->schema([
                        Forms\Components\DateTimePicker::make('expires_at')
                            ->label('Featured until')
                            ->seconds(false)
                            ->default(fn () => now()->addDays(HeroSlide::FEATURE_DAYS))
                            ->required()
                            ->helperText('Slides leave the hero automatically. Default: '.HeroSlide::FEATURE_DAYS.' days. Afterwards the hero shows the newest and trending titles.'),
                        Forms\Components\TextInput::make('order')
                            ->label('Display order')
                            ->numeric()
                            ->default(0)
                            ->required()
                            ->helperText('Lower numbers appear first.'),
                        Forms\Components\Toggle::make('is_active')
                            ->label('Active')
                            ->default(true)
                            ->helperText('Inactive slides never show, even before they expire.'),
                    ])->columns(3),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['movie', 'tvShow']))
            ->columns([
                \App\Filament\Forms\PublicMediaColumn::make('poster')
                    ->label('Poster')
                    ->getStateUsing(fn (HeroSlide $record) => $record->tvShow?->thumbnail ?? $record->movie?->thumbnail)
                    ->size(50),
                Tables\Columns\TextColumn::make('title')
                    ->label('Title')
                    ->getStateUsing(fn (HeroSlide $record) => $record->tvShow?->title ?? $record->movie?->title ?? 'Missing title')
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                        ->whereHas('movie', fn (Builder $query) => $query->where('title', 'like', "%{$search}%"))
                        ->orWhereHas('tvShow', fn (Builder $query) => $query->where('title', 'like', "%{$search}%"))))
                    ->weight('bold'),
                Tables\Columns\TextColumn::make('type')
                    ->getStateUsing(fn (HeroSlide $record) => $record->tv_show_id || in_array(strtoupper((string) $record->movie?->media_type), ['SERIES', 'TV_SHOW', 'TVSHOW'], true) ? 'TV show' : 'Movie')
                    ->badge()
                    ->color(fn (string $state) => $state === 'TV show' ? 'info' : 'success'),
                Tables\Columns\TextColumn::make('status')
                    ->getStateUsing(fn (HeroSlide $record) => ! $record->is_active ? 'Off' : ($record->isExpired() ? 'Expired' : 'Live'))
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'Live' => 'success',
                        'Expired' => 'warning',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('expires_at')
                    ->label('Featured until')
                    ->dateTime('M j, H:i')
                    ->description(fn (HeroSlide $record) => $record->expires_at?->diffForHumans())
                    ->sortable(),
                Tables\Columns\TextColumn::make('order')
                    ->sortable()
                    ->badge()
                    ->color('primary'),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(['live' => 'Live', 'expired' => 'Expired', 'off' => 'Off'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'live' => $query->live(),
                        'expired' => $query->where('is_active', true)->where('expires_at', '<=', now()),
                        'off' => $query->where('is_active', false),
                        default => $query,
                    }),
                Tables\Filters\SelectFilter::make('type')
                    ->options(['movie' => 'Movie', 'tv_show' => 'TV show'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'tv_show' => $query->whereNotNull('tv_show_id'),
                        'movie' => $query->whereNull('tv_show_id'),
                        default => $query,
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('featureAgain')
                    ->label('Feature again')
                    ->icon('heroicon-o-arrow-path')
                    ->color('success')
                    ->visible(fn (HeroSlide $record) => ! $record->is_active || $record->isExpired())
                    ->action(function (HeroSlide $record) {
                        static::featureAgain($record);
                        Notification::make()->success()->title('Featured for another '.HeroSlide::FEATURE_DAYS.' days')->send();
                    }),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('featureAgain')
                        ->label('Feature again ('.HeroSlide::FEATURE_DAYS.' days)')
                        ->icon('heroicon-o-arrow-path')
                        ->action(fn (Collection $records) => $records->each(fn (HeroSlide $record) => static::featureAgain($record)))
                        ->deselectRecordsAfterCompletion(),
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('order', 'asc');
    }

    public static function featureAgain(HeroSlide $record): void
    {
        $record->forceFill([
            'is_active' => true,
            'expires_at' => now()->addDays(HeroSlide::FEATURE_DAYS),
        ])->save();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListHeroSlides::route('/'),
            'create' => Pages\CreateHeroSlide::route('/create'),
            'edit' => Pages\EditHeroSlide::route('/{record}/edit'),
        ];
    }
}
