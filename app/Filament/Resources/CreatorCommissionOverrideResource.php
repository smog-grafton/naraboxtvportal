<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CreatorCommissionOverrideResource\Pages;
use App\Models\CreatorCommissionOverride;
use App\Models\Movie;
use App\Models\TVShow;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CreatorCommissionOverrideResource extends Resource
{
    protected static ?string $model = CreatorCommissionOverride::class;

    protected static ?string $navigationIcon = 'heroicon-o-scale';

    protected static ?string $navigationLabel = 'Commission Overrides';

    protected static ?string $navigationGroup = 'Creator Program';

    protected static ?int $navigationSort = 8;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('user_id')->label('Creator')->relationship('creator', 'name')->searchable()->required(),
            Forms\Components\Select::make('content_type')->label('Scope')->options([
                '' => 'All future creator titles', Movie::class => 'Specific movie', TVShow::class => 'Specific TV show',
            ])->live(),
            Forms\Components\TextInput::make('content_id')->numeric()->visible(fn (Forms\Get $get) => filled($get('content_type')))
                ->helperText('Enter the movie or TV show ID when this override is title-specific.'),
            Forms\Components\TextInput::make('creator_share_bps')->label('Creator share')->numeric()->minValue(0)->maxValue(10000)->suffix('bps')->required(),
            Forms\Components\TextInput::make('narabox_share_bps')->label('NaraBox share')->numeric()->minValue(0)->maxValue(10000)->suffix('bps')->required(),
            Forms\Components\Toggle::make('is_active')->label('Active')->default(true),
            Forms\Components\DateTimePicker::make('effective_from'),
            Forms\Components\DateTimePicker::make('effective_until'),
            Forms\Components\Textarea::make('reason')->required()->rows(4)->columnSpanFull(),
            Forms\Components\Select::make('created_by')->relationship('createdBy', 'name')->searchable()->default(fn () => auth()->id()),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('creator.name')->label('Creator')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('content_type')->label('Scope')->formatStateUsing(fn ($state) => match ($state) {
                Movie::class => 'Movie', TVShow::class => 'TV show', default => 'All future titles'
            }),
            Tables\Columns\TextColumn::make('content_id')->label('Title ID'),
            Tables\Columns\TextColumn::make('creator_share_bps')->label('Creator')->formatStateUsing(fn ($state) => ((int) $state / 100).'%'),
            Tables\Columns\TextColumn::make('narabox_share_bps')->label('NaraBox')->formatStateUsing(fn ($state) => ((int) $state / 100).'%'),
            Tables\Columns\IconColumn::make('is_active')->label('Active')->boolean(),
            Tables\Columns\TextColumn::make('effective_until')->dateTime(),
        ])->actions([Tables\Actions\EditAction::make()])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCreatorCommissionOverrides::route('/'),
            'create' => Pages\CreateCreatorCommissionOverride::route('/create'),
            'edit' => Pages\EditCreatorCommissionOverride::route('/{record}/edit'),
        ];
    }
}
