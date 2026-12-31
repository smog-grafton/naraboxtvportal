<?php

namespace App\Filament\Resources;

use App\Filament\Forms\PublicMediaUpload;
use App\Filament\Resources\PlayerIntroResource\Pages;
use App\Models\PlayerIntro;
use App\Services\Storage\LaravelAssetUrlResolver;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;

/** Schedules the logo intro the website plays before a film or episode starts. */
class PlayerIntroResource extends Resource
{
    protected static ?string $model = PlayerIntro::class;

    protected static ?string $navigationIcon = 'heroicon-o-sparkles';

    protected static ?string $navigationGroup = 'Content Management';

    protected static ?string $navigationLabel = 'Player intros';

    protected static ?string $modelLabel = 'player intro';

    protected static ?int $navigationSort = 7;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Intro')
                ->description('Plays on the website just before a film or episode starts. The apps do not play it.')
                ->schema([
                    Forms\Components\TextInput::make('name')->required()->maxLength(120),
                    Forms\Components\Select::make('built_in')
                        ->label('Video')
                        ->options(PlayerIntro::BUILT_IN)
                        ->placeholder('Upload my own video')
                        ->live(),
                    static::videoUpload('video_path')
                        ->label('Video file (MP4)')
                        ->maxSize(12288)
                        ->required(fn (Get $get) => blank($get('built_in')))
                        ->helperText('Up to 8 seconds, 1920×1080, H.264, under 12 MB. End on black so the film follows on smoothly.'),
                    static::videoUpload('video_path_small')
                        ->label('Smaller file for phones (optional)')
                        ->maxSize(6144)
                        ->helperText('The same video at 1280×720.'),
                ])->columns(2),
            Forms\Components\Section::make('How it shows')
                ->schema([
                    Forms\Components\Select::make('plays_before')->label('Plays before')
                        ->options(PlayerIntro::PLAYS_BEFORE)->default('all')->selectablePlaceholder(false)->required(),
                    Forms\Components\Select::make('frequency')->label('How often one viewer sees it')
                        ->options(PlayerIntro::FREQUENCIES)->default('always')->selectablePlaceholder(false)->required()
                        ->helperText('In between, the film starts straight away.'),
                ])->columns(2),
            Forms\Components\Section::make('Schedule')
                ->description('Kampala time. An intro with dates plays instead of the one without dates. When it ends, the one without dates comes back by itself.')
                ->schema([
                    Forms\Components\DateTimePicker::make('starts_at')->label('Plays from')->seconds(false)
                        ->timezone(PlayerIntro::TIMEZONE)->helperText('Leave empty to start straight away.'),
                    Forms\Components\DateTimePicker::make('ends_at')->label('Plays until')->seconds(false)
                        ->timezone(PlayerIntro::TIMEZONE)->after('starts_at')->helperText('Leave empty to play without an end date.'),
                    Forms\Components\Toggle::make('is_active')->label('Switched on')->default(true),
                ])->columns(2),
        ]);
    }

    private static function videoUpload(string $name): PublicMediaUpload
    {
        return PublicMediaUpload::make($name)
            ->directory('player-intros')
            ->acceptedFileTypes(['video/mp4'])
            ->visible(fn (Get $get) => blank($get('built_in')))
            // The admin's file preview reads images only. Videos have the Preview button in the list.
            ->previewable(false)
            ->getUploadedFileUsing(static fn (string $file): array => [
                'name' => basename(parse_url($file, PHP_URL_PATH) ?: $file),
                'size' => rescue(fn () => Storage::disk('public')->size($file), 0, false),
                'type' => 'video/mp4',
                'url' => app(LaravelAssetUrlResolver::class)->publicUrl($file),
            ]);
    }

    public static function table(Table $table): Table
    {
        $playing = null;

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->searchable()->weight('bold')
                    ->description(fn (PlayerIntro $record) => PlayerIntro::BUILT_IN[$record->built_in] ?? 'Uploaded video'),
                Tables\Columns\TextColumn::make('status')
                    ->getStateUsing(function (PlayerIntro $record) use (&$playing): string {
                        $playing ??= [PlayerIntro::playing('movies')?->getKey(), PlayerIntro::playing('episodes')?->getKey()];

                        return match (true) {
                            ! $record->is_active => 'Off',
                            $record->hasEnded() => 'Ended',
                            ! $record->hasStarted() => 'Scheduled',
                            in_array($record->getKey(), $playing, true) => 'Playing now',
                            default => 'Waiting its turn',
                        };
                    })
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'Playing now' => 'success',
                        'Scheduled', 'Waiting its turn' => 'info',
                        default => 'gray',
                    }),
                // Saved through the model, so the website hears about it.
                Tables\Columns\ToggleColumn::make('is_active')->label('On')
                    ->disabled(fn (PlayerIntro $record) => ! static::canEdit($record)),
                Tables\Columns\TextColumn::make('plays_before')->label('Plays before')
                    ->formatStateUsing(fn (string $state) => PlayerIntro::PLAYS_BEFORE[$state] ?? $state)
                    ->description(fn (PlayerIntro $record) => PlayerIntro::FREQUENCIES[$record->frequency] ?? null),
                Tables\Columns\TextColumn::make('starts_at')->label('From')->dateTime('j M Y, H:i', PlayerIntro::TIMEZONE)->placeholder('Always')->sortable(),
                Tables\Columns\TextColumn::make('ends_at')->label('Until')->dateTime('j M Y, H:i', PlayerIntro::TIMEZONE)->placeholder('No end date')->sortable(),
            ])
            ->defaultSort('id', 'desc')
            ->actions([
                Tables\Actions\Action::make('preview')
                    ->icon('heroicon-o-play')
                    ->color('gray')
                    ->modalHeading(fn (PlayerIntro $record) => $record->name)
                    ->modalContent(fn (PlayerIntro $record) => view('filament.resources.player-intro-preview', ['url' => $record->previewUrl()]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make()->requiresConfirmation(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPlayerIntros::route('/'),
            'create' => Pages\CreatePlayerIntro::route('/create'),
            'edit' => Pages\EditPlayerIntro::route('/{record}/edit'),
        ];
    }
}
