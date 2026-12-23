<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CreatorSubscriptionResource\Pages;
use App\Models\CreatorSubscription;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CreatorSubscriptionResource extends Resource
{
    protected static ?string $model = CreatorSubscription::class;

    protected static ?string $navigationIcon = 'heroicon-o-credit-card';

    protected static ?string $navigationLabel = 'Creator Subscriptions';

    protected static ?string $navigationGroup = 'Creator Program';

    protected static ?int $navigationSort = 2;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('user_id')->label('Creator')->relationship('user', 'name')->searchable()->required(),
            Forms\Components\Select::make('creator_plan_id')->label('Plan')->relationship('plan', 'name')->searchable()->preload()->required(),
            Forms\Components\Select::make('status')->options([
                'active' => 'Active', 'expired' => 'Expired', 'pending' => 'Pending',
                'cancelled' => 'Cancelled', 'suspended' => 'Suspended',
            ])->default('pending')->required(),
            Forms\Components\TextInput::make('amount_paid_minor')->label('Amount paid')->numeric()->minValue(0)->prefix('UGX')->required(),
            Forms\Components\DateTimePicker::make('started_at'),
            Forms\Components\DateTimePicker::make('expires_at'),
            Forms\Components\TextInput::make('payment_reference')->maxLength(255)->unique(ignoreRecord: true),
            Forms\Components\Toggle::make('auto_renew')->default(false),
            Forms\Components\KeyValue::make('metadata')->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('user.name')->label('Creator')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('plan.name')->label('Plan')->sortable(),
            Tables\Columns\TextColumn::make('started_at')->dateTime()->sortable(),
            Tables\Columns\TextColumn::make('expires_at')->dateTime()->sortable(),
            Tables\Columns\TextColumn::make('status')->badge()->color(fn (string $state) => match ($state) {
                'active' => 'success', 'pending' => 'warning', 'suspended' => 'danger', default => 'gray',
            }),
            Tables\Columns\TextColumn::make('amount_paid_minor')->label('Paid')->money('UGX'),
            Tables\Columns\TextColumn::make('payment_reference')->copyable()->toggleable(),
            Tables\Columns\IconColumn::make('auto_renew')->boolean(),
            Tables\Columns\TextColumn::make('created_at')->dateTime()->sortable(),
        ])->filters([
            Tables\Filters\SelectFilter::make('status')->options(['active' => 'Active', 'expired' => 'Expired', 'pending' => 'Pending', 'cancelled' => 'Cancelled', 'suspended' => 'Suspended']),
        ])->actions([Tables\Actions\EditAction::make()])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCreatorSubscriptions::route('/'),
            'create' => Pages\CreateCreatorSubscription::route('/create'),
            'edit' => Pages\EditCreatorSubscription::route('/{record}/edit'),
        ];
    }
}
