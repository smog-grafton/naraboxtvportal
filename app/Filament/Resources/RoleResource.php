<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RoleResource\Pages;
use App\Models\Permission;
use App\Models\Role;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class RoleResource extends Resource
{
    protected static ?string $model = Role::class;

    protected static ?string $navigationIcon = 'heroicon-o-key';

    protected static ?string $navigationGroup = 'System';

    protected static ?string $navigationLabel = 'Roles & Permissions';

    protected static ?int $navigationSort = 10;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Role')
                ->schema([
                    Forms\Components\TextInput::make('display_name')
                        ->required()
                        ->maxLength(255),
                    Forms\Components\TextInput::make('name')
                        ->required()
                        ->maxLength(100)
                        ->unique(ignoreRecord: true)
                        ->disabled(fn (?Role $record): bool => $record?->isSystemRole() ?? false)
                        ->dehydrated(fn (?Role $record): bool => ! ($record?->isSystemRole() ?? false))
                        ->dehydrateStateUsing(fn (string $state): string => Str::slug($state, '_'))
                        ->helperText('Stable internal name. It cannot be changed for built-in production roles.'),
                    Forms\Components\Textarea::make('description')
                        ->columnSpanFull(),
                ])->columns(2),
            Forms\Components\Section::make('Admin panel permissions')
                ->description('Access is denied unless explicitly selected. The Administrator role remains an unconditional safety override.')
                ->schema([
                    Forms\Components\CheckboxList::make('permissions')
                        ->relationship(
                            name: 'permissions',
                            titleAttribute: 'display_name',
                            modifyQueryUsing: fn ($query) => $query->orderBy('group')->orderBy('display_name')
                        )
                        ->getOptionLabelFromRecordUsing(fn (Permission $record): string => "{$record->group} — {$record->display_name}")
                        ->searchable()
                        ->bulkToggleable()
                        ->columns(2)
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('display_name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('name')->badge()->searchable(),
                Tables\Columns\TextColumn::make('permissions_count')->counts('permissions')->label('Permissions')->sortable(),
                Tables\Columns\TextColumn::make('users_count')->counts('users')->label('Users')->sortable(),
                Tables\Columns\TextColumn::make('description')->limit(70)->wrap(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make()
                    ->requiresConfirmation()
                    ->visible(fn (Role $record): bool => static::canDelete($record)),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRoles::route('/'),
            'create' => Pages\CreateRole::route('/create'),
            'edit' => Pages\EditRole::route('/{record}/edit'),
        ];
    }

    public static function canDelete(Model $record): bool
    {
        return parent::canDelete($record)
            && $record instanceof Role
            && ! $record->isSystemRole()
            && ! $record->users()->exists();
    }
}
