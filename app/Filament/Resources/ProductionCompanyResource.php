<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ProductionCompanyResource\Pages;
use App\Models\Country;
use App\Models\ProductionCompany;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class ProductionCompanyResource extends Resource
{
    protected static ?string $model = ProductionCompany::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $navigationGroup = 'Catalogue';

    protected static ?string $navigationLabel = 'Production Companies';

    protected static ?int $navigationSort = 2;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Company')->schema([
                Forms\Components\TextInput::make('name')->required()->maxLength(255),
                Forms\Components\TextInput::make('slug')->maxLength(255)->unique(ignoreRecord: true)->helperText('Generated from the name when left blank.'),
                Forms\Components\Select::make('country_code')->label('Country')->options(fn () => Country::query()->where('is_active', true)->orderBy('name')->pluck('name', 'code')->all())->searchable(),
                Forms\Components\FileUpload::make('logo')->image()->directory('production-companies'),
                Forms\Components\Textarea::make('description')->columnSpanFull(),
                Forms\Components\TextInput::make('contact_email')->email(),
                Forms\Components\TextInput::make('website')->url(),
                Forms\Components\Toggle::make('is_active')->default(true),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            \App\Filament\Forms\PublicMediaColumn::make('logo')->label('Logo')->size(36),
            Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('country_code')->label('Country')->badge(),
            Tables\Columns\TextColumn::make('movies_count')->counts('movies')->label('Movies'),
            Tables\Columns\TextColumn::make('tv_shows_count')->counts('tvShows')->label('Shows'),
            Tables\Columns\IconColumn::make('is_active')->label('Active')->boolean(),
        ])->actions([Tables\Actions\EditAction::make()])->defaultSort('name');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListProductionCompanies::route('/'), 'create' => Pages\CreateProductionCompany::route('/create'), 'edit' => Pages\EditProductionCompany::route('/{record}/edit')];
    }
}
