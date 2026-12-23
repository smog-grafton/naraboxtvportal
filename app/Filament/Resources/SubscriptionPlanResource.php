<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SubscriptionPlanResource\Pages;
use App\Models\SubscriptionPlan;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class SubscriptionPlanResource extends Resource
{
    protected static ?string $model = SubscriptionPlan::class;

    protected static ?string $navigationIcon = 'heroicon-o-credit-card';
    protected static ?string $navigationLabel = 'Subscription Plans';
    protected static ?string $modelLabel = 'Subscription Plan';
    protected static ?string $pluralModelLabel = 'Subscription Plans';
    protected static ?string $navigationGroup = 'Payment Management';
    protected static ?int $navigationSort = 1;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Plan Information')
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Forms\Set $set, $state) => $set('slug', Str::slug($state))),
                        Forms\Components\TextInput::make('slug')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        Forms\Components\Textarea::make('description')
                            ->rows(3),
                        Forms\Components\FileUpload::make('artwork_path')
                            ->label('Optional plan artwork')
                            ->image()
                            ->disk('public')
                            ->directory('subscription-plans')
                            ->maxSize(2048)
                            ->nullable(),
                    ])->columns(2),

                Forms\Components\Section::make('Pricing & Duration')
                    ->schema([
                        Forms\Components\TextInput::make('duration_days')
                            ->label('Duration (Days)')
                            ->required()
                            ->numeric()
                            ->minValue(1),
                        Forms\Components\TextInput::make('price')
                            ->label('Price (UGX)')
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->prefix('UGX'),
                    ])->columns(2),

                Forms\Components\Section::make('Devices & subscription sharing')
                    ->description('Blank device/stream limits mean unlimited. Existing sessions stay signed in when a plan is reduced. Stream limits are shared across subscription members; linked-device limits apply per account.')
                    ->schema([
                        Forms\Components\Toggle::make('device_pairing_enabled')->default(true),
                        Forms\Components\TextInput::make('max_linked_devices')->numeric()->integer()->minValue(1)->maxValue(100)->nullable(),
                        Forms\Components\TextInput::make('max_concurrent_streams')->numeric()->integer()->minValue(1)->maxValue(100)->nullable(),
                        Forms\Components\Toggle::make('subscription_sharing_enabled')->default(false),
                        Forms\Components\TextInput::make('max_shared_members')->numeric()->integer()->minValue(0)->maxValue(100)->default(0)->required(),
                    ])->columns(2),

                Forms\Components\Section::make('Features')
                    ->schema([
                        Forms\Components\Repeater::make('features')
                            ->schema([
                                Forms\Components\TextInput::make('feature')
                                    ->label('Feature')
                                    ->required(),
                            ])
                            ->defaultItems(3)
                            ->itemLabel(fn (array $state): ?string => $state['feature'] ?? null),
                    ]),

                Forms\Components\Section::make('Settings')
                    ->schema([
                        Forms\Components\Toggle::make('is_active')
                            ->label('Active')
                            ->default(true),
                        Forms\Components\TextInput::make('sort_order')
                            ->label('Sort Order')
                            ->numeric()
                            ->default(0),
                    ])->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('duration_days')
                    ->label('Duration')
                    ->suffix(' days')
                    ->sortable(),
                Tables\Columns\TextColumn::make('price')
                    ->label('Price')
                    ->money('UGX')
                    ->sortable(),
                Tables\Columns\IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean()
                    ->sortable(),
                Tables\Columns\TextColumn::make('sort_order')
                    ->label('Order')
                    ->numeric()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Active'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('sort_order', 'asc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSubscriptionPlans::route('/'),
            'create' => Pages\CreateSubscriptionPlan::route('/create'),
            'edit' => Pages\EditSubscriptionPlan::route('/{record}/edit'),
        ];
    }
}
