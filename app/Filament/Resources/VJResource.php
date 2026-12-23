<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VJResource\Pages;
use App\Filament\Resources\VJResource\RelationManagers\ClaimsRelationManager;
use App\Filament\Resources\VJResource\RelationManagers\MoviesRelationManager;
use App\Filament\Resources\VJResource\RelationManagers\OwnershipHistoryRelationManager;
use App\Filament\Resources\VJResource\RelationManagers\TVShowsRelationManager;
use App\Models\CreatorEarning;
use App\Models\Movie;
use App\Models\TVShow;
use App\Models\User;
use App\Models\VJ;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class VJResource extends Resource
{
    protected static ?string $model = VJ::class;

    protected static ?string $navigationIcon = 'heroicon-o-microphone';

    protected static ?string $navigationLabel = 'VJs';

    protected static ?string $modelLabel = 'VJ';

    protected static ?string $pluralModelLabel = 'VJs';

    protected static ?string $navigationGroup = 'Content Management';

    protected static ?int $navigationSort = 4;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Basic Information')
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Forms\Set $set, ?string $state) => $set('slug', Str::slug($state))),
                        Forms\Components\TextInput::make('slug')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->helperText('Auto-generated from name'),
                        Forms\Components\Textarea::make('bio')
                            ->rows(4)
                            ->columnSpanFull(),
                        Forms\Components\TagsInput::make('languages'),
                        Forms\Components\TextInput::make('location')->maxLength(255),
                        Forms\Components\TextInput::make('public_email')->email()->maxLength(255),
                        Forms\Components\KeyValue::make('official_links')
                            ->keyLabel('Network')
                            ->valueLabel('Public URL')
                            ->columnSpanFull(),
                        Forms\Components\Select::make('user_id')
                            ->label('Linked creator account')
                            ->relationship('user', 'name')
                            ->searchable()
                            ->preload()
                            ->helperText('Optional. Leave blank for NaraBox Managed VJs; only future title revenue follows a newly linked creator.'),
                    ])->columns(2),

                Forms\Components\Section::make('Media')
                    ->schema([
                        \App\Filament\Forms\PublicMediaUpload::make('image')
                            ->label('Profile Image')
                            ->image()
                            ->directory('vjs/profiles')
                            ->imageEditor()
                            ->imageEditorAspectRatios([
                                '1:1',
                            ])
                            ->maxSize(5120) // 5MB
                            ->required()
                            ->helperText('Upload a square profile image (recommended: 400x400px)')
                            ->columnSpanFull(),
                        \App\Filament\Forms\PublicMediaUpload::make('banner')
                            ->label('Banner Image')
                            ->image()
                            ->directory('vjs/banners')
                            ->imageEditor()
                            ->imageEditorAspectRatios([
                                '16:9',
                            ])
                            ->maxSize(10240) // 10MB
                            ->helperText('Upload a banner image (recommended: 1920x1080px)')
                            ->columnSpanFull(),
                    ]),

                Forms\Components\Section::make('Statistics')
                    ->schema([
                        Forms\Components\TextInput::make('rating')
                            ->numeric()
                            ->step(0.1)
                            ->minValue(0)
                            ->maxValue(5)
                            ->default(0)
                            ->required(),
                        Forms\Components\TextInput::make('translated_count')
                            ->label('Translated Count')
                            ->numeric()
                            ->default(0)
                            ->required(),
                    ])->columns(2),

                Forms\Components\Section::make('Verification & Featuring')
                    ->schema([
                        Forms\Components\Toggle::make('is_verified')
                            ->label('Verified Creator')
                            ->helperText('Show verified badge on VJ cards and profile')
                            ->default(false),
                        Forms\Components\Toggle::make('is_featured')
                            ->label('Featured VJ')
                            ->helperText('Show this VJ in the Featured VJs section on the homepage')
                            ->default(false),
                        Forms\Components\TextInput::make('featured_order')
                            ->label('Featured Order')
                            ->numeric()
                            ->minValue(0)
                            ->helperText('Lower numbers appear first among featured VJs'),
                    ])->columns(2),

                Forms\Components\Section::make('Specialties')
                    ->schema([
                        Forms\Components\Select::make('genres')
                            ->multiple()
                            ->relationship('genres', 'name')
                            ->preload()
                            ->searchable()
                            ->label('Genre Specialties'),
                    ]),

                Forms\Components\Toggle::make('is_active')
                    ->label('Active')
                    ->default(true),

                Forms\Components\Section::make('Push Notification on Save')
                    ->schema([
                        Forms\Components\Toggle::make('send_push_on_save')
                            ->label('Send push notification after save')
                            ->default(false),
                        Forms\Components\TextInput::make('push_title')
                            ->label('Notification title')
                            ->maxLength(255)
                            ->helperText('Defaults to VJ name if left empty.'),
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
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                \App\Filament\Forms\PublicMediaColumn::make('image')
                    ->label('Photo')
                    ->size(50)
                    ->circular(),
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                Tables\Columns\TextColumn::make('ownership_type')
                    ->label('Ownership')
                    ->state(fn (VJ $record) => $record->user_id ? 'Creator Managed' : 'NaraBox Managed')
                    ->badge()
                    ->color(fn (string $state) => $state === 'Creator Managed' ? 'success' : 'gray'),
                Tables\Columns\TextColumn::make('revenue_beneficiary')
                    ->label('Revenue beneficiary')
                    ->state(fn (VJ $record) => $record->user?->name ?? 'NaraBox'),
                Tables\Columns\TextColumn::make('movies_count')->counts('movies')->label('Movies')->sortable(),
                Tables\Columns\TextColumn::make('tv_shows_count')->counts('tvShows')->label('Shows')->sortable(),
                Tables\Columns\TextColumn::make('revenue_generated')
                    ->label('Revenue')
                    ->state(fn (VJ $record) => static::earningsFor($record, 'gross_amount_minor'))
                    ->money('UGX'),
                Tables\Columns\TextColumn::make('creator_earnings')
                    ->label('Creator earnings')
                    ->state(fn (VJ $record) => $record->user_id ? static::earningsFor($record, 'creator_amount_minor') : 0)
                    ->money('UGX'),
                Tables\Columns\TextColumn::make('narabox_earnings')
                    ->label('NaraBox earnings')
                    ->state(fn (VJ $record) => static::earningsFor($record, 'platform_amount_minor'))
                    ->money('UGX'),
                Tables\Columns\TextColumn::make('rating')
                    ->sortable()
                    ->badge()
                    ->color(fn ($state) => $state >= 4.5 ? 'success' : ($state >= 4 ? 'warning' : 'gray')),
                Tables\Columns\TextColumn::make('translated_count')
                    ->label('Translations')
                    ->sortable()
                    ->badge()
                    ->color('info'),
                Tables\Columns\IconColumn::make('is_featured')
                    ->label('Featured')
                    ->boolean()
                    ->sortable(),
                Tables\Columns\IconColumn::make('is_verified')
                    ->label('Verified')
                    ->boolean()
                    ->sortable(),
                Tables\Columns\TextColumn::make('genres.name')
                    ->label('Specialties')
                    ->badge()
                    ->separator(','),
                Tables\Columns\IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Active'),
                Tables\Filters\TernaryFilter::make('is_featured')
                    ->label('Featured'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\Action::make('link_creator')
                    ->label('Link Creator')
                    ->icon('heroicon-o-link')
                    ->visible(fn (VJ $record) => ! $record->user_id)
                    ->form([
                        Forms\Components\Select::make('user_id')->label('Creator account')
                            ->options(fn () => User::query()->orderBy('name')->limit(1000)->pluck('name', 'id')->all())
                            ->searchable()->required(),
                    ])
                    ->action(function (VJ $record, array $data): void {
                        $record->update(['user_id' => $data['user_id']]);
                        Notification::make()->title('VJ linked to creator')->success()->send();
                    }),
                Tables\Actions\Action::make('unlink_creator')
                    ->label('Unlink Creator')
                    ->icon('heroicon-o-link-slash')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (VJ $record) => (bool) $record->user_id)
                    ->action(function (VJ $record): void {
                        $record->update(['user_id' => null]);
                        Notification::make()->title('VJ is now NaraBox Managed')->success()->send();
                    }),
                Tables\Actions\Action::make('view_creator')
                    ->label('View Creator')
                    ->icon('heroicon-o-user')
                    ->url('/admin/creators')
                    ->visible(fn (VJ $record) => (bool) $record->user_id),
                Tables\Actions\Action::make('view_revenue')
                    ->label('View Revenue')
                    ->icon('heroicon-o-currency-dollar')
                    ->url('/admin/creator-earnings'),
                Tables\Actions\Action::make('view_titles')
                    ->label('View Titles')
                    ->icon('heroicon-o-film')
                    ->url(fn (VJ $record) => "/admin/vjs/{$record->id}/edit"),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('rating', 'desc');
    }

    /**
     * Enforce a maximum of 14 featured VJs.
     */
    public static function beforeSave(Model $record): void
    {
        if ($record->is_featured) {
            $count = VJ::where('is_featured', true)
                ->where('id', '!=', $record->id ?? 0)
                ->count();

            if ($count >= 14) {
                $record->is_featured = false;

                Notification::make()
                    ->title('Featured limit reached')
                    ->body('You can only feature up to 14 VJs on the homepage. Un-feature another VJ first.')
                    ->danger()
                    ->send();
            }
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVJS::route('/'),
            'create' => Pages\CreateVJ::route('/create'),
            'edit' => Pages\EditVJ::route('/{record}/edit'),
        ];
    }

    public static function getRelations(): array
    {
        return [
            MoviesRelationManager::class,
            TVShowsRelationManager::class,
            ClaimsRelationManager::class,
            OwnershipHistoryRelationManager::class,
        ];
    }

    private static function earningsFor(VJ $vj, string $column): int
    {
        $movieIds = $vj->movies()->select('id');
        $showIds = $vj->tvShows()->select('id');

        return (int) CreatorEarning::query()
            ->where(function ($query) use ($movieIds, $showIds): void {
                $query->where(function ($movies) use ($movieIds): void {
                    $movies->where('earnable_type', Movie::class)->whereIn('earnable_id', $movieIds);
                })->orWhere(function ($shows) use ($showIds): void {
                    $shows->where('earnable_type', TVShow::class)->whereIn('earnable_id', $showIds);
                });
            })
            ->sum($column);
    }
}
