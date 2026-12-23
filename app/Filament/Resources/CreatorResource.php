<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CreatorResource\Pages;
use App\Models\User;
use App\Services\CreatorProgramService;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CreatorResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationLabel = 'Creators';

    protected static ?string $navigationGroup = 'Creator Program';

    protected static ?int $navigationSort = 0;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['creatorApplication', 'creatorPermission', 'vjProfile', 'mediaLibraryProfile'])
            ->where(function (Builder $query): void {
                $query->whereHas('creatorApplication')
                    ->orWhereHas('vjProfile')
                    ->orWhereHas('mediaLibraryProfile');
            });
    }

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('email')->searchable()->copyable(),
            Tables\Columns\TextColumn::make('creatorApplication.creator_type')->label('Creator type')->badge(),
            Tables\Columns\TextColumn::make('creatorApplication.status')->label('Application')->badge(),
            Tables\Columns\TextColumn::make('creatorPermission.permission_preset')->label('Permissions')->badge(),
            Tables\Columns\TextColumn::make('creator_plan')->label('Current plan')->state(fn (User $record) => app(CreatorProgramService::class)->currentPlanPayload($record)['name']),
            Tables\Columns\IconColumn::make('creatorPermission.monetization_enabled')->label('Monetization')->boolean(),
            Tables\Columns\IconColumn::make('creatorPermission.withdrawals_enabled')->label('Withdrawals')->boolean(),
        ])->actions([
            Tables\Actions\Action::make('application')->label('Application')->icon('heroicon-o-document-text')
                ->url(fn (User $record) => $record->creatorApplication ? "/admin/creator-applications/{$record->creatorApplication->id}" : null)
                ->visible(fn (User $record) => (bool) $record->creatorApplication),
            Tables\Actions\Action::make('wallet')->label('Wallet')->icon('heroicon-o-wallet')
                ->url(fn (User $record) => $record->creatorWallet ? "/admin/creator-wallets/{$record->creatorWallet->id}" : null)
                ->visible(fn (User $record) => (bool) $record->creatorWallet),
        ])->defaultSort('name');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListCreators::route('/')];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
