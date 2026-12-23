<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CreatorProgramSettingResource\Pages;
use App\Models\CreatorProgramSetting;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CreatorProgramSettingResource extends Resource
{
    protected static ?string $model = CreatorProgramSetting::class;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationLabel = 'Program Settings';

    protected static ?string $navigationGroup = 'Creator Program';

    protected static ?int $navigationSort = 9;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('key')->required()->unique(ignoreRecord: true)->helperText('Stable backend configuration key.'),
            Forms\Components\TextInput::make('label')->required(),
            Forms\Components\TextInput::make('group_name')->required()->default('general'),
            Forms\Components\Textarea::make('value')->required()->rows(3)
                ->formatStateUsing(fn ($state) => json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))
                ->dehydrateStateUsing(function (?string $state) {
                    $decoded = json_decode((string) $state, true);

                    return json_last_error() === JSON_ERROR_NONE ? $decoded : $state;
                })
                ->helperText('Valid JSON is decoded to its native setting value. Plain text is stored as text.'),
            Forms\Components\Textarea::make('description')->rows(3)->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('group_name')->badge()->sortable(),
            Tables\Columns\TextColumn::make('label')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('key')->copyable(),
            Tables\Columns\TextColumn::make('value')->formatStateUsing(fn ($state) => json_encode($state, JSON_UNESCAPED_SLASHES))->limit(60),
            Tables\Columns\TextColumn::make('updated_at')->dateTime()->sortable(),
        ])->filters([Tables\Filters\SelectFilter::make('group_name')->options([
            'processing' => 'Processing', 'monetization' => 'Monetization', 'finance' => 'Finance', 'general' => 'General',
        ])])->actions([Tables\Actions\EditAction::make()])->defaultSort('group_name');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCreatorProgramSettings::route('/'),
            'create' => Pages\CreateCreatorProgramSetting::route('/create'),
            'edit' => Pages\EditCreatorProgramSetting::route('/{record}/edit'),
        ];
    }
}
