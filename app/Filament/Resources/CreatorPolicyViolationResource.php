<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CreatorPolicyViolationResource\Pages;
use App\Models\CreatorPolicyViolation;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CreatorPolicyViolationResource extends Resource
{
    protected static ?string $model = CreatorPolicyViolation::class;

    protected static ?string $navigationIcon = 'heroicon-o-shield-exclamation';

    protected static ?string $navigationLabel = 'Policy Violations';

    protected static ?string $navigationGroup = 'Creator Program';

    protected static ?int $navigationSort = 7;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('user_id')->label('Creator')->relationship('user', 'name')->searchable()->required(),
            Forms\Components\TextInput::make('title')->required(),
            Forms\Components\TextInput::make('strikes')->numeric()->minValue(1)->maxValue(10)->default(1)->required(),
            Forms\Components\Select::make('status')->options(['active' => 'Active', 'resolved' => 'Resolved', 'withdrawn' => 'Withdrawn'])->default('active')->required(),
            Forms\Components\Textarea::make('reason')->required()->rows(4)->columnSpanFull(),
            Forms\Components\DateTimePicker::make('suspension_ends_at'),
            Forms\Components\DateTimePicker::make('resolved_at'),
            Forms\Components\Select::make('issued_by')->relationship('issuer', 'name')->searchable()->default(fn () => auth()->id()),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('user.name')->label('Creator')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('title')->searchable(),
            Tables\Columns\TextColumn::make('strikes')->badge()->color('warning'),
            Tables\Columns\TextColumn::make('status')->badge()->color(fn (string $state) => $state === 'active' ? 'danger' : 'success'),
            Tables\Columns\TextColumn::make('suspension_ends_at')->dateTime(),
            Tables\Columns\TextColumn::make('created_at')->dateTime()->sortable(),
        ])->filters([Tables\Filters\SelectFilter::make('status')->options(['active' => 'Active', 'resolved' => 'Resolved', 'withdrawn' => 'Withdrawn'])])
            ->actions([Tables\Actions\EditAction::make()])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCreatorPolicyViolations::route('/'),
            'create' => Pages\CreateCreatorPolicyViolation::route('/create'),
            'edit' => Pages\EditCreatorPolicyViolation::route('/{record}/edit'),
        ];
    }
}
