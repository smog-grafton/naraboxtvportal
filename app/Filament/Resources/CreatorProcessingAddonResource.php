<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CreatorProcessingAddonResource\Pages;
use App\Models\CreatorProcessingAddon;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class CreatorProcessingAddonResource extends Resource
{
    protected static ?string $model = CreatorProcessingAddon::class;

    protected static ?string $navigationIcon = 'heroicon-o-plus-circle';

    protected static ?string $navigationLabel = 'Processing Add-ons';

    protected static ?string $navigationGroup = 'Creator Program';

    protected static ?int $navigationSort = 4;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')->required()->live(onBlur: true)
                ->afterStateUpdated(fn (Forms\Set $set, ?string $state) => $set('slug', Str::slug($state))),
            Forms\Components\TextInput::make('slug')->required()->unique(ignoreRecord: true),
            Forms\Components\TextInput::make('price_minor')->label('Price')->numeric()->minValue(0)->prefix('UGX')->required(),
            Forms\Components\Select::make('processing_profile_id')->label('Processing profile')->relationship('processingProfile', 'name')->searchable()->preload(),
            Forms\Components\TextInput::make('storage_multiplier')->numeric()->step(0.01)->minValue(1)->default(1)->required(),
            Forms\Components\Toggle::make('is_enabled')->label('Enabled')->default(true),
            Forms\Components\Textarea::make('description')->rows(3)->columnSpanFull(),
            Forms\Components\KeyValue::make('metadata')->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('price_minor')->label('Price')->money('UGX')->sortable(),
            Tables\Columns\TextColumn::make('processingProfile.name')->label('Profile'),
            Tables\Columns\TextColumn::make('storage_multiplier')->suffix('×'),
            Tables\Columns\IconColumn::make('is_enabled')->label('Enabled')->boolean(),
            Tables\Columns\TextColumn::make('updated_at')->dateTime()->sortable(),
        ])->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCreatorProcessingAddons::route('/'),
            'create' => Pages\CreateCreatorProcessingAddon::route('/create'),
            'edit' => Pages\EditCreatorProcessingAddon::route('/{record}/edit'),
        ];
    }
}
