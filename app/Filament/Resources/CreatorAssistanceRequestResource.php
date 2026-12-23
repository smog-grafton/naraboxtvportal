<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CreatorAssistanceRequestResource\Pages;
use App\Models\CreatorAssistanceRequest;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CreatorAssistanceRequestResource extends Resource
{
    protected static ?string $model = CreatorAssistanceRequest::class;

    protected static ?string $navigationIcon = 'heroicon-o-inbox-stack';

    protected static ?string $navigationLabel = 'Assistance Requests';

    protected static ?string $navigationGroup = 'Creator Program';

    protected static ?int $navigationSort = 6;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('user_id')->label('Creator')->relationship('user', 'name')->searchable()->required(),
            Forms\Components\Select::make('creator_assistance_service_id')->label('Service')->relationship('service', 'name')->searchable(),
            Forms\Components\TextInput::make('title')->required(),
            Forms\Components\TextInput::make('year')->numeric()->minValue(1888)->maxValue(now()->year + 2),
            Forms\Components\Select::make('vj_id')->label('VJ')->relationship('vj', 'name')->searchable(),
            Forms\Components\Select::make('creator_processing_addon_id')->label('Processing add-on')->relationship('processingAddon', 'name')->searchable(),
            Forms\Components\TextInput::make('fee_minor')->label('Configured fee')->numeric()->minValue(0)->prefix('UGX')->required(),
            Forms\Components\Select::make('status')->options([
                'submitted' => 'Submitted', 'under_review' => 'Under review', 'in_progress' => 'In progress',
                'completed' => 'Completed', 'declined' => 'Declined', 'cancelled' => 'Cancelled',
            ])->required(),
            Forms\Components\TextInput::make('telegram_url')->url()->maxLength(2048)->columnSpanFull(),
            Forms\Components\TextInput::make('video_url')->url()->maxLength(2048)->columnSpanFull(),
            Forms\Components\Textarea::make('notes')->rows(4)->columnSpanFull(),
            Forms\Components\KeyValue::make('requested_monetization')->columnSpanFull(),
            Forms\Components\TagsInput::make('subscription_plan_ids')->columnSpanFull(),
            Forms\Components\Textarea::make('admin_notes')->rows(4)->columnSpanFull(),
            Forms\Components\Select::make('reviewed_by')->relationship('reviewer', 'name')->searchable(),
            Forms\Components\DateTimePicker::make('reviewed_at'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('user.name')->label('Creator')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('title')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('service.name')->label('Service'),
            Tables\Columns\TextColumn::make('processingAddon.name')->label('Processing option')->toggleable(),
            Tables\Columns\TextColumn::make('fee_minor')->label('Fee')->money('UGX'),
            Tables\Columns\TextColumn::make('status')->badge(),
            Tables\Columns\TextColumn::make('created_at')->label('Requested')->dateTime()->sortable(),
        ])->filters([
            Tables\Filters\SelectFilter::make('status')->options(['submitted' => 'Submitted', 'under_review' => 'Under review', 'in_progress' => 'In progress', 'completed' => 'Completed', 'declined' => 'Declined', 'cancelled' => 'Cancelled']),
        ])->actions([Tables\Actions\EditAction::make()])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCreatorAssistanceRequests::route('/'),
            'create' => Pages\CreateCreatorAssistanceRequest::route('/create'),
            'edit' => Pages\EditCreatorAssistanceRequest::route('/{record}/edit'),
        ];
    }
}
