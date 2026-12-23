<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CatalogCollectionResource\Pages;
use App\Models\CatalogCollection;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CatalogCollectionResource extends Resource
{
    protected static ?string $model = CatalogCollection::class;

    protected static ?string $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?string $navigationGroup = 'Catalogue';

    protected static ?string $navigationLabel = 'Catalogue Collections';

    protected static ?int $navigationSort = 3;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')->required()->maxLength(255),
            Forms\Components\TextInput::make('slug')->required()->maxLength(255)->unique(ignoreRecord: true),
            Forms\Components\Textarea::make('description')->columnSpanFull(),
            Forms\Components\FileUpload::make('image')->image()->directory('catalogue-collections'),
            Forms\Components\TextInput::make('sort_order')->numeric()->minValue(0)->default(0),
            Forms\Components\CheckboxList::make('platform_visibility')
                ->options(['web' => 'Web', 'android_mobile' => 'Android', 'android_tv' => 'Android TV', 'ios' => 'iOS'])
                ->columns(2),
            Forms\Components\Toggle::make('is_active')->default(true),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\ImageColumn::make('image')->label('Image')->size(36),
            Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('slug')->toggleable(),
            Tables\Columns\TextColumn::make('movies_count')->counts('movies')->label('Movies'),
            Tables\Columns\TextColumn::make('tv_shows_count')->counts('tvShows')->label('Shows'),
            Tables\Columns\TextColumn::make('sort_order')->sortable(),
            Tables\Columns\IconColumn::make('is_active')->label('Active')->boolean(),
        ])->actions([Tables\Actions\EditAction::make()])->defaultSort('sort_order');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListCatalogCollections::route('/'), 'create' => Pages\CreateCatalogCollection::route('/create'), 'edit' => Pages\EditCatalogCollection::route('/{record}/edit')];
    }
}
