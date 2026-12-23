<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CreatorProcessingProfileResource\Pages;
use App\Models\CreatorProcessingProfile;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class CreatorProcessingProfileResource extends Resource
{
    protected static ?string $model = CreatorProcessingProfile::class;

    protected static ?string $navigationIcon = 'heroicon-o-film';

    protected static ?string $navigationLabel = 'Processing Profiles';

    protected static ?string $navigationGroup = 'Creator Program';

    protected static ?int $navigationSort = 3;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')->required()->live(onBlur: true)
                ->afterStateUpdated(fn (Forms\Set $set, ?string $state) => $set('slug', Str::slug($state))),
            Forms\Components\TextInput::make('slug')->required()->unique(ignoreRecord: true),
            Forms\Components\Select::make('maximum_resolution')->options([480 => '480p', 720 => '720p', 1080 => '1080p'])->required(),
            Forms\Components\Toggle::make('fast_start')->default(true),
            Forms\Components\Toggle::make('hls_enabled')->label('HLS delivery')->default(false),
            Forms\Components\Toggle::make('enhanced_streaming')->default(false),
            Forms\Components\Toggle::make('is_creator_default')->label('Creator default')->default(false),
            Forms\Components\Toggle::make('is_active')->label('Active')->default(true),
            Forms\Components\KeyValue::make('encoder_options')->keyLabel('Teletyde option')->valueLabel('Value')->columnSpanFull()
                ->helperText('Use only Teletyde processing contract keys: mode, target_height, rf, max_frame_rate, fast_start, encoder_preset, require_compatible and audio_stream_index.'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('slug')->copyable(),
            Tables\Columns\TextColumn::make('maximum_resolution')->suffix('p')->sortable(),
            Tables\Columns\IconColumn::make('fast_start')->boolean(),
            Tables\Columns\IconColumn::make('hls_enabled')->label('HLS')->boolean(),
            Tables\Columns\IconColumn::make('enhanced_streaming')->label('Enhanced')->boolean(),
            Tables\Columns\IconColumn::make('is_creator_default')->label('Default')->boolean(),
            Tables\Columns\IconColumn::make('is_active')->label('Active')->boolean(),
        ])->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCreatorProcessingProfiles::route('/'),
            'create' => Pages\CreateCreatorProcessingProfile::route('/create'),
            'edit' => Pages\EditCreatorProcessingProfile::route('/{record}/edit'),
        ];
    }
}
