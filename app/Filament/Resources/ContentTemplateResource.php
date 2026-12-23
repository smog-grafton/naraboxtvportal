<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ContentTemplateResource\Pages;
use App\Filament\Support\SourceSettingsFields;
use App\Models\Category;
use App\Models\ContentTemplate;
use App\Models\VJ;
use App\Services\ContentCreation\ContentTemplateService;
use App\Services\ContentCreation\TemplateSettings;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * VJ content templates: reusable, allowlisted creation defaults. Editing,
 * duplicating, setting a default or archiving a template only affects new
 * titles; existing titles and source jobs keep their own values.
 */
class ContentTemplateResource extends Resource
{
    protected static ?string $model = ContentTemplate::class;

    protected static ?string $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?string $navigationLabel = 'VJ Templates';

    protected static ?string $modelLabel = 'VJ template';

    protected static ?string $pluralModelLabel = 'VJ templates';

    protected static ?string $navigationGroup = 'Content Management';

    protected static ?int $navigationSort = 3;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Template')
                ->schema([
                    Forms\Components\Select::make('vj_id')
                        ->label('VJ')
                        ->relationship('vj', 'name')
                        ->searchable()
                        ->preload()
                        ->required()
                        ->disabledOn('edit')
                        ->dehydrated(),
                    Forms\Components\TextInput::make('name')
                        ->required()
                        ->maxLength(120)
                        ->placeholder('Standard, Free, Special …'),
                    Forms\Components\Select::make('scope')
                        ->label('Use for')
                        ->options(ContentTemplate::SCOPES)
                        ->default(ContentTemplate::SCOPE_BOTH)
                        ->required()
                        ->live(),
                    Forms\Components\Toggle::make('is_default')
                        ->label('Default for this VJ')
                        ->helperText('Applied automatically when this VJ is chosen on a new title.'),
                ])->columns(2),
            Forms\Components\Section::make('Defaults for new titles')
                ->statePath('settings')
                ->schema(static::settingsSchema()),
        ]);
    }

    /** @return array<int, Forms\Components\Component> */
    public static function settingsSchema(): array
    {
        return [
            Forms\Components\Select::make('category_id')
                ->label('Category')
                ->options(fn () => Category::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()
                ->placeholder('VJ Translated (automatic)')
                ->helperText('Leave blank to use the "VJ Translated" category, resolved by slug.'),
            Forms\Components\Select::make('additional_category_ids')
                ->label('Additional categories (TV)')
                ->options(fn () => Category::query()->orderBy('name')->pluck('name', 'id')->all())
                ->multiple()
                ->searchable()
                ->visible(fn (Get $get): bool => $get('../scope') !== ContentTemplate::SCOPE_MOVIE),
            Forms\Components\Toggle::make('is_free')
                ->label('Free access')
                ->live()
                ->afterStateUpdated(function (?bool $state, Set $set): void {
                    if ($state) {
                        $set('is_premium', false);
                        $set('price_rent', null);
                        $set('price_buy', null);
                    }
                }),
            Forms\Components\Toggle::make('is_premium')
                ->label('Premium (subscription)')
                ->live()
                ->afterStateUpdated(fn (?bool $state, Set $set) => $state ? $set('is_free', false) : null),
            Forms\Components\TextInput::make('price_rent')
                ->label('Rent (UGX)')
                ->numeric()
                ->minValue(0)
                ->hidden(fn (Get $get): bool => (bool) $get('is_free')),
            Forms\Components\TextInput::make('price_buy')
                ->label('Buy (UGX)')
                ->numeric()
                ->minValue(0)
                ->hidden(fn (Get $get): bool => (bool) $get('is_free')),
            Forms\Components\Toggle::make('is_featured')->label('Feature on homepage'),
            Forms\Components\Toggle::make('download_enabled')->label('Downloads enabled'),
            Forms\Components\Select::make('metadata_source')
                ->label('Content source')
                ->options(['tmdb' => 'TMDB', 'manual' => 'Manual'])
                ->selectablePlaceholder(false),
            Forms\Components\Placeholder::make('plan_note')
                ->label('Subscription plan')
                ->content('Per-title plan selection is not available in admin forms, so templates do not set a plan.'),
            Forms\Components\Fieldset::make('Video source')
                ->schema(SourceSettingsFields::make([
                    'type' => 'source_type',
                    'quality' => 'source_quality',
                    'format' => 'source_format',
                    'storage_target' => 'source_storage_target',
                    'processing_mode' => 'source_processing_mode',
                ]))
                ->columns(3),
            Forms\Components\Placeholder::make('notifications_note')
                ->label('Notifications')
                ->content('Push, email and inbox notifications are always off for new titles and are chosen per title.'),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('vj:id,name'))
            ->columns([
                Tables\Columns\TextColumn::make('vj.name')->label('VJ')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('scope')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ContentTemplate::SCOPES[$state] ?? $state),
                Tables\Columns\IconColumn::make('is_default')->label('Default')->boolean(),
                Tables\Columns\TextColumn::make('summary')
                    ->label('Settings')
                    ->state(fn (ContentTemplate $record): string => TemplateSettings::summary(
                        app(ContentTemplateService::class)->resolve('tpl:'.$record->id, $record->scope === ContentTemplate::SCOPE_TV ? 'tv' : 'movie')?->settings
                            ?? (array) $record->settings,
                        $record->scope === ContentTemplate::SCOPE_TV ? 'tv' : 'movie',
                    ))
                    ->wrap(),
                Tables\Columns\TextColumn::make('archived_at')->label('Archived')->dateTime()->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('updated_at')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('vj_id')
            ->filters([
                Tables\Filters\SelectFilter::make('vj_id')->label('VJ')->relationship('vj', 'name')->searchable()->preload(),
                Tables\Filters\TernaryFilter::make('archived')
                    ->label('Archived')
                    ->placeholder('Active only')
                    ->trueLabel('Archived only')
                    ->falseLabel('All')
                    ->queries(
                        true: fn (Builder $query) => $query->whereNotNull('archived_at'),
                        false: fn (Builder $query) => $query,
                        blank: fn (Builder $query) => $query->whereNull('archived_at'),
                    ),
            ])
            ->headerActions([
                Tables\Actions\Action::make('saveStandard')
                    ->label('Save a VJ\'s Standard')
                    ->icon('heroicon-o-bookmark')
                    ->visible(fn (): bool => static::canCreate())
                    ->form([
                        Forms\Components\Select::make('vj_id')->label('VJ')
                            ->options(fn () => VJ::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->searchable()->required(),
                    ])
                    ->modalDescription('Every VJ already uses the computed Standard (VJ Translated, Premium, Rent UGX 1,200, Buy UGX 3,200, featured, downloads on, Telescope 720p MP4, 720p Compact, Auto storage). Saving it lets you edit it.')
                    ->action(function (array $data): void {
                        static::attempt(fn () => app(ContentTemplateService::class)->save([
                            'vj_id' => (int) $data['vj_id'],
                            'name' => TemplateSettings::STANDARD_NAME,
                            'scope' => ContentTemplate::SCOPE_BOTH,
                            'settings' => TemplateSettings::base('tv'),
                            'is_default' => ! ContentTemplate::query()->active()->where('vj_id', $data['vj_id'])->where('is_default', true)->exists(),
                        ], auth()->user()), 'Standard template saved.');
                    }),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->visible(fn (ContentTemplate $record): bool => ! $record->isArchived() && static::canEdit($record)),
                Tables\Actions\Action::make('setDefault')
                    ->label('Make default')
                    ->icon('heroicon-o-star')
                    ->visible(fn (ContentTemplate $record): bool => ! $record->is_default && ! $record->isArchived() && static::canEdit($record))
                    ->action(fn (ContentTemplate $record) => static::attempt(
                        fn () => app(ContentTemplateService::class)->setDefault($record, auth()->user()),
                        'Default template updated. Existing titles are unchanged.',
                    )),
                Tables\Actions\Action::make('duplicate')
                    ->icon('heroicon-o-document-duplicate')
                    ->visible(fn (): bool => static::canCreate())
                    ->action(fn (ContentTemplate $record) => static::attempt(
                        fn () => app(ContentTemplateService::class)->duplicate($record, auth()->user()),
                        'Template duplicated.',
                    )),
                Tables\Actions\Action::make('archive')
                    ->icon('heroicon-o-archive-box')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Archived templates are hidden from new titles. Existing titles and jobs are not changed.')
                    ->visible(fn (ContentTemplate $record): bool => ! $record->isArchived() && static::canEdit($record))
                    ->action(fn (ContentTemplate $record) => static::attempt(
                        fn () => app(ContentTemplateService::class)->archive($record, auth()->user()),
                        'Template archived.',
                    )),
                Tables\Actions\Action::make('restore')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->visible(fn (ContentTemplate $record): bool => $record->isArchived() && static::canEdit($record))
                    ->action(fn (ContentTemplate $record) => static::attempt(
                        fn () => app(ContentTemplateService::class)->restore($record, auth()->user()),
                        'Template restored.',
                    )),
            ]);
    }

    /** Run a template operation and report validation problems as a notification. */
    public static function attempt(callable $operation, string $success): void
    {
        try {
            $operation();
            Notification::make()->success()->title($success)->send();
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title('Template not saved')
                ->body(new HtmlString(e(collect($exception->errors())->flatten()->implode(' '))))
                ->send();
        }
    }

    /** Re-key service validation errors to the form fields they belong to. */
    public static function formValidationException(ValidationException $exception): ValidationException
    {
        $errors = [];
        foreach ($exception->errors() as $key => $messages) {
            $root = explode('.', $key)[0];
            $path = in_array($root, ['vj_id', 'name', 'scope', 'is_default', 'template'], true) ? 'data.'.$key : 'data.settings.'.$key;
            $errors[$path] = $messages;
        }

        return ValidationException::withMessages($errors);
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListContentTemplates::route('/'),
            'create' => Pages\CreateContentTemplate::route('/create'),
            'edit' => Pages\EditContentTemplate::route('/{record}/edit'),
        ];
    }
}
