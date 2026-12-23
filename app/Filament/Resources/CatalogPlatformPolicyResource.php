<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CatalogPlatformPolicyResource\Pages;
use App\Models\CatalogPlatformPolicy;
use App\Models\Country;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CatalogPlatformPolicyResource extends Resource
{
    protected static ?string $model = CatalogPlatformPolicy::class;

    protected static ?string $navigationIcon = 'heroicon-o-device-phone-mobile';

    protected static ?string $navigationGroup = 'Catalogue';

    protected static ?string $navigationLabel = 'iOS Catalogue';

    protected static ?int $navigationSort = 4;

    public static function canCreate(): bool
    {
        return ! CatalogPlatformPolicy::query()->where('platform', 'ios')->exists();
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('iOS Catalogue')
                ->description('When enabled, iPhone and iPad receive only Uganda-country movies and shows across every catalogue screen. Pending iOS reviews do not block Ugandan titles. Android, TV and web retain the full catalogue.')
                ->schema([
                    Forms\Components\Hidden::make('platform')->default('ios'),
                    Forms\Components\Toggle::make('restrict_to_uganda')
                        ->label('Restrict iOS to Uganda only')
                        ->helperText('ON: only Ugandan movies and shows. OFF: the full catalogue. This is independent of the title’s iOS review status.')
                        ->default(true),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('platform')->badge(),
            Tables\Columns\IconColumn::make('restrict_to_uganda')->label('Uganda only on iOS')->boolean(),
            Tables\Columns\TextColumn::make('allowed_country_codes')
                ->label('Allowed countries')
                ->formatStateUsing(static function ($state): string {
                    if (is_string($state)) {
                        $decoded = json_decode($state, true);
                        $state = is_array($decoded)
                            ? $decoded
                            : preg_split('/\s*,\s*/', trim($state), -1, PREG_SPLIT_NO_EMPTY);
                    }

                    return implode(', ', is_array($state) ? $state : []);
                }),
            Tables\Columns\TextColumn::make('version')->label('Policy version'),
            Tables\Columns\TextColumn::make('updated_at')->dateTime()->sortable(),
        ])->actions([Tables\Actions\EditAction::make()])->defaultSort('platform');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListCatalogPlatformPolicies::route('/'), 'create' => Pages\CreateCatalogPlatformPolicy::route('/create'), 'edit' => Pages\EditCatalogPlatformPolicy::route('/{record}/edit')];
    }
}
