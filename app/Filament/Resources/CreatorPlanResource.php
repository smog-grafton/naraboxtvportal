<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CreatorPlanResource\Pages;
use App\Models\CreatorPlan;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class CreatorPlanResource extends Resource
{
    protected static ?string $model = CreatorPlan::class;

    protected static ?string $navigationIcon = 'heroicon-o-sparkles';

    protected static ?string $navigationLabel = 'Creator Plans';

    protected static ?string $navigationGroup = 'Creator Program';

    protected static ?int $navigationSort = 1;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Plan and revenue share')->schema([
                Forms\Components\TextInput::make('name')->required()->live(onBlur: true)
                    ->afterStateUpdated(fn (Forms\Set $set, ?string $state) => $set('slug', Str::slug($state))),
                Forms\Components\TextInput::make('slug')->required()->unique(ignoreRecord: true),
                Forms\Components\TextInput::make('monthly_price_minor')->label('Monthly price')->numeric()->minValue(0)->prefix('UGX')->required(),
                Forms\Components\TextInput::make('creator_share_bps')->label('Creator share')->numeric()->minValue(0)->maxValue(10000)->suffix('bps')->required(),
                Forms\Components\TextInput::make('narabox_share_bps')->label('NaraBox share')->numeric()->minValue(0)->maxValue(10000)->suffix('bps')->required()
                    ->helperText('Creator and NaraBox shares must total 10,000 bps (100%).'),
            ])->columns(2),
            Forms\Components\Section::make('Processing and capacity')->schema([
                Forms\Components\Select::make('processing_priority')->options(['standard' => 'Standard', 'high' => 'High', 'managed' => 'Managed'])->required(),
                Forms\Components\Select::make('default_processing_profile_id')->label('Default processing profile')
                    ->relationship('processingProfile', 'name')->searchable()->preload()->required(),
                Forms\Components\TextInput::make('active_title_limit')->numeric()->minValue(1)->helperText('Leave blank for no plan-defined limit.'),
                Forms\Components\TextInput::make('concurrent_processing_limit')->numeric()->minValue(1)->maxValue(10)->default(1)->required(),
                Forms\Components\TextInput::make('storage_allowance_bytes')->numeric()->minValue(0)->helperText('Leave blank when storage is measured from actual sources.'),
            ])->columns(2),
            Forms\Components\Section::make('Entitlements')->schema([
                Forms\Components\Toggle::make('advanced_analytics')->default(false),
                Forms\Components\Toggle::make('campaign_tools')->default(false),
                Forms\Components\Toggle::make('enhanced_processing_eligibility')->label('Enhanced processing eligibility')->default(false),
                Forms\Components\Toggle::make('managed_assistance_eligibility')->default(true),
                Forms\Components\Toggle::make('is_active')->label('Active')->default(true),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('monthly_price_minor')->label('Monthly')->money('UGX')->sortable(),
            Tables\Columns\TextColumn::make('creator_share_bps')->label('Creator')->formatStateUsing(fn ($state) => ((int) $state / 100).'%')->sortable(),
            Tables\Columns\TextColumn::make('narabox_share_bps')->label('NaraBox')->formatStateUsing(fn ($state) => ((int) $state / 100).'%')->sortable(),
            Tables\Columns\TextColumn::make('processing_priority')->badge(),
            Tables\Columns\TextColumn::make('processingProfile.name')->label('Default profile'),
            Tables\Columns\IconColumn::make('is_active')->label('Active')->boolean(),
        ])->actions([Tables\Actions\EditAction::make()])->defaultSort('monthly_price_minor');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCreatorPlans::route('/'),
            'create' => Pages\CreateCreatorPlan::route('/create'),
            'edit' => Pages\EditCreatorPlan::route('/{record}/edit'),
        ];
    }
}
