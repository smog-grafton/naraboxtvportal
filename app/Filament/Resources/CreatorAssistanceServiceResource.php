<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CreatorAssistanceServiceResource\Pages;
use App\Models\CreatorAssistanceService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class CreatorAssistanceServiceResource extends Resource
{
    protected static ?string $model = CreatorAssistanceService::class;

    protected static ?string $navigationIcon = 'heroicon-o-lifebuoy';

    protected static ?string $navigationLabel = 'Managed Assistance';

    protected static ?string $navigationGroup = 'Creator Program';

    protected static ?int $navigationSort = 5;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')->required()->live(onBlur: true)
                ->afterStateUpdated(fn (Forms\Set $set, ?string $state) => $set('slug', Str::slug($state))),
            Forms\Components\TextInput::make('slug')->required()->unique(ignoreRecord: true),
            Forms\Components\TextInput::make('fee_minor')->label('Fee')->numeric()->minValue(0)->prefix('UGX')->required(),
            Forms\Components\Toggle::make('is_enabled')->label('Enabled')->default(true),
            Forms\Components\Textarea::make('description')->required()->rows(4)->columnSpanFull(),
            Forms\Components\KeyValue::make('metadata')->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('fee_minor')->label('Fee')->money('UGX')->sortable(),
            Tables\Columns\TextColumn::make('description')->limit(70),
            Tables\Columns\IconColumn::make('is_enabled')->label('Enabled')->boolean(),
            Tables\Columns\TextColumn::make('updated_at')->dateTime()->sortable(),
        ])->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCreatorAssistanceServices::route('/'),
            'create' => Pages\CreateCreatorAssistanceService::route('/create'),
            'edit' => Pages\EditCreatorAssistanceService::route('/{record}/edit'),
        ];
    }
}
