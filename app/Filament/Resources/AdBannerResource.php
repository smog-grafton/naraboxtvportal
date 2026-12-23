<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AdBannerResource\Pages;
use App\Models\AdBanner;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class AdBannerResource extends Resource
{
    protected static ?string $model = AdBanner::class;

    protected static ?string $navigationIcon = 'heroicon-o-rectangle-group';
    protected static ?string $navigationLabel = 'Ad Banners';
    protected static ?string $modelLabel = 'Ad Banner';
    protected static ?string $pluralModelLabel = 'Ad Banners';
    protected static ?string $navigationGroup = 'Monetization';

    /** Where the website and the phone app can show a banner. Both read these exact keys. */
    public const PLACES = [
        'all' => 'Everywhere',
        'home_top' => 'Home: below the hero',
        'home_middle' => 'Home: middle',
        'home_bottom' => 'Home: bottom',
        'movies' => 'Movies page',
        'series' => 'TV shows page',
        'vjs' => 'VJ pages',
        'title' => 'Movie and TV show pages',
        'news' => 'News',
        'search' => 'Search',
    ];

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Banner')
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('slug')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        Forms\Components\Select::make('type')
                            ->required()
                            ->options([
                                'image' => 'Image banner',
                                'script' => 'Script/HTML banner',
                            ])
                            ->default('image'),
                        Forms\Components\TextInput::make('target_url')
                            ->url()
                            ->maxLength(1024)
                            ->helperText('Destination URL when the banner is clicked (for image banners).'),
                    ])->columns(2),

                Forms\Components\Section::make('Content')
                    ->schema([
                        Forms\Components\FileUpload::make('image_path')
                            ->label('Banner image')
                            ->image()
                            ->directory('banners')
                            ->maxSize(10240)
                            ->helperText('Used when the type is an image. A wide picture works best, about 1600 x 400.'),
                        Forms\Components\Textarea::make('script_content')
                            ->label('Script / HTML')
                            ->rows(6)
                            ->helperText('Raw script/HTML from ad network (used when type = script). Render safely on the frontend.'),
                    ])->columns(2),

                Forms\Components\Section::make('Placement & Targeting')
                    ->schema([
                        Forms\Components\Select::make('placement')
                            ->label('Where it shows')
                            ->required()
                            // A banner saved before this list existed keeps the word that was typed for it.
                            ->options(fn (?AdBanner $record): array => self::PLACES + (filled($record?->placement) && ! isset(self::PLACES[$record->placement])
                                ? [$record->placement => $record->placement.' (older name)']
                                : []))
                            ->default('home_top')
                            ->native(false)
                            ->helperText('A banner made for one place wins over a banner for everywhere.'),
                        Forms\Components\Select::make('platform')
                            ->label('Platform')
                            ->options([
                                'all' => 'All',
                                'app' => 'App only',
                                'web' => 'Web only',
                            ])
                            ->default('all')
                            ->helperText('The phone app shows image banners only.')
                            ->required(),
                        Forms\Components\TextInput::make('width')
                            ->numeric()
                            ->minValue(0)
                            ->label('Width (px)'),
                        Forms\Components\TextInput::make('height')
                            ->numeric()
                            ->minValue(0)
                            ->label('Height (px)'),
                        Forms\Components\Toggle::make('is_active')
                            ->default(true)
                            ->label('Active'),
                        Forms\Components\TextInput::make('sort_order')
                            ->numeric()
                            ->default(0)
                            ->label('Sort order'),
                        Forms\Components\DateTimePicker::make('active_from')
                            ->label('Active from'),
                        Forms\Components\DateTimePicker::make('active_until')
                            ->label('Active until'),
                        Forms\Components\Textarea::make('notes')
                            ->rows(3),
                    ])->columns(3),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('placement')
                    ->label('Where')
                    ->formatStateUsing(fn (?string $state): string => self::PLACES[$state] ?? (string) $state)
                    ->badge(),
                Tables\Columns\TextColumn::make('platform')
                    ->badge(),
                Tables\Columns\TextColumn::make('type')
                    ->badge(),
                Tables\Columns\IconColumn::make('is_active')
                    ->boolean(),
                Tables\Columns\TextColumn::make('active_from')
                    ->dateTime()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('active_until')
                    ->dateTime()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('sort_order')
                    ->numeric()
                    ->sortable(),
            ])
            ->filters([])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAdBanners::route('/'),
            'create' => Pages\CreateAdBanner::route('/create'),
            'edit' => Pages\EditAdBanner::route('/{record}/edit'),
        ];
    }
}

