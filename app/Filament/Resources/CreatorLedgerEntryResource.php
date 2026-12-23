<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CreatorLedgerEntryResource\Pages;
use App\Models\CreatorLedgerEntry;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CreatorLedgerEntryResource extends Resource
{
    protected static ?string $model = CreatorLedgerEntry::class;

    protected static ?string $navigationIcon = 'heroicon-o-book-open';

    protected static ?string $navigationLabel = 'Creator Ledger';

    protected static ?string $navigationGroup = 'Creator Finance';

    protected static ?int $navigationSort = 3;

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('user.name')->label('Creator')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('entry_type')->badge()->sortable(),
            Tables\Columns\TextColumn::make('amount_minor')->label('Amount')->money('UGX')->sortable(),
            Tables\Columns\TextColumn::make('bucket')->badge(),
            Tables\Columns\TextColumn::make('status')->badge(),
            Tables\Columns\TextColumn::make('description')->limit(60),
            Tables\Columns\TextColumn::make('reference_id')->label('Reference')->copyable()->toggleable(),
            Tables\Columns\TextColumn::make('created_at')->dateTime()->sortable(),
        ])->filters([
            Tables\Filters\SelectFilter::make('bucket')->options(['pending' => 'Pending', 'available' => 'Available', 'reserved' => 'Reserved', 'paid' => 'Paid', 'reversed' => 'Reversed']),
            Tables\Filters\SelectFilter::make('entry_type'),
        ])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListCreatorLedgerEntries::route('/')];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
