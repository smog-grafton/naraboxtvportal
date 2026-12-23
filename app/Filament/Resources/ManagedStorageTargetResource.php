<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ManagedStorageTargetResource\Pages;
use App\Models\ManagedStorageTarget;
use App\Services\Storage\LaravelAssetMigrationService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Validation\Rule;

class ManagedStorageTargetResource extends Resource
{
    protected static ?string $model = ManagedStorageTarget::class;

    protected static ?string $navigationIcon = 'heroicon-o-circle-stack';

    protected static ?string $navigationGroup = 'System';

    protected static ?string $navigationLabel = 'Object Storage Targets';

    protected static ?string $modelLabel = 'Object Storage Target';

    protected static ?string $pluralModelLabel = 'Object Storage Targets';

    protected static ?int $navigationSort = 89;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Target identity')
                ->description('The target key is what Movie, Episode, NBX, and storage migration records retain. It is not a provider credential.')
                ->schema([
                    Forms\Components\TextInput::make('key')
                        ->required()
                        ->alphaDash()
                        ->maxLength(80)
                        ->unique(ignoreRecord: true)
                        ->rules([Rule::notIn(array_keys((array) config('storage_targets.targets', [])))])
                        ->readOnly(fn (string $operation): bool => $operation === 'edit')
                        ->helperText('Use a new stable key, for example `r2_archive` or `contabo_eu_media`. Existing configured keys cannot be replaced here.'),
                    Forms\Components\TextInput::make('label')->required()->maxLength(120),
                    Forms\Components\Select::make('provider')
                        ->required()
                        ->options([
                            'contabo' => 'Contabo Object Storage',
                            'cloudflare_r2' => 'Cloudflare R2',
                            's3_compatible' => 'Other S3-compatible storage',
                        ])
                        ->default('s3_compatible'),
                    Forms\Components\TextInput::make('priority')->required()->numeric()->minValue(0)->default(100),
                    Forms\Components\Toggle::make('enabled')->default(true),
                    Forms\Components\Toggle::make('writable')->default(true),
                ])->columns(2),
            Forms\Components\Section::make('Endpoint and public delivery')
                ->description('These values are used to write objects and build the playback/public URL. Use the provider’s public/custom-domain base URL, without an object key.')
                ->schema([
                    Forms\Components\TextInput::make('endpoint')->required()->url()->maxLength(255),
                    Forms\Components\TextInput::make('region')->required()->maxLength(80)->default('auto'),
                    Forms\Components\TextInput::make('bucket')->required()->maxLength(255),
                    Forms\Components\TextInput::make('public_url')->label('Public URL base')->required()->url()->maxLength(255),
                    Forms\Components\TextInput::make('path_prefix')->required()->maxLength(255)->default('videos'),
                    Forms\Components\Toggle::make('use_path_style_endpoint')->label('Use path-style endpoint')->default(true),
                ])->columns(2),
            Forms\Components\Section::make('Write credentials')
                ->description('Stored encrypted with the application key. They are never displayed after save and never included in API or target-status responses.')
                ->schema([
                    Forms\Components\TextInput::make('access_key')
                        ->label('Access key ID')
                        ->password()
                        ->revealable()
                        ->required(fn (string $operation): bool => $operation === 'create')
                        ->formatStateUsing(fn (): ?string => null)
                        ->dehydrated(fn (?string $state): bool => filled($state)),
                    Forms\Components\TextInput::make('secret_key')
                        ->label('Secret access key')
                        ->password()
                        ->revealable()
                        ->required(fn (string $operation): bool => $operation === 'create')
                        ->formatStateUsing(fn (): ?string => null)
                        ->dehydrated(fn (?string $state): bool => filled($state)),
                ])->columns(2),
            Forms\Components\Section::make('Capacity guardrail')
                ->description('Optional accounting limits used by automatic video destination selection. Set capacity to 0 only when the provider has no meaningful quota limit.')
                ->schema([
                    Forms\Components\TextInput::make('capacity_bytes')->required()->numeric()->minValue(0)->default(0),
                    Forms\Components\TextInput::make('reserve_percent')->required()->numeric()->minValue(0)->maxValue(100)->default(10),
                    Forms\Components\TextInput::make('known_used_bytes')->required()->numeric()->minValue(0)->default(0),
                    Forms\Components\DateTimePicker::make('known_used_at'),
                ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('label')->searchable()->sortable()->weight('bold'),
                Tables\Columns\TextColumn::make('key')->copyable()->searchable(),
                Tables\Columns\TextColumn::make('provider')->badge(),
                Tables\Columns\TextColumn::make('bucket')->searchable(),
                Tables\Columns\TextColumn::make('endpoint')->limit(45)->toggleable(),
                Tables\Columns\TextColumn::make('public_url')->label('Public URL')->limit(45)->toggleable(),
                Tables\Columns\TextColumn::make('priority')->sortable(),
                Tables\Columns\IconColumn::make('enabled')->boolean(),
                Tables\Columns\IconColumn::make('writable')->boolean(),
                Tables\Columns\TextColumn::make('updated_at')->dateTime()->sortable(),
            ])
            ->actions([
                Tables\Actions\Action::make('test')
                    ->label('Test')
                    ->icon('heroicon-o-heart')
                    ->action(function (ManagedStorageTarget $record): void {
                        $result = app(LaravelAssetMigrationService::class)->healthCheck($record->key);
                        Notification::make()
                            ->title($result['ok'] ? 'Storage healthy' : 'Storage test failed')
                            ->body($result['message'])
                            ->{$result['ok'] ? 'success' : 'danger'}()
                            ->send();
                    }),
                Tables\Actions\EditAction::make(),
            ])
            ->defaultSort('priority', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListManagedStorageTargets::route('/'),
            'create' => Pages\CreateManagedStorageTarget::route('/create'),
            'edit' => Pages\EditManagedStorageTarget::route('/{record}/edit'),
        ];
    }
}
