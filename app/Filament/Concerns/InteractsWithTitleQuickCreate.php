<?php

namespace App\Filament\Concerns;

use App\Filament\Support\TitleEditActions;
use App\Filament\Support\TitleQuickCreate;
use App\Models\ContentTemplate;
use App\Models\Movie;
use App\Models\VJ;
use App\Services\ContentCreation\ContentTemplateService;
use App\Services\ContentCreation\DuplicateTitleException;
use App\Services\ContentCreation\DuplicateTitleGuard;
use App\Services\ContentCreation\ResolvedTemplate;
use App\Services\ContentCreation\TemplateFormState;
use App\Services\ContentCreation\TemplateSettings;
use App\Services\ContentCreation\TitleAccessRules;
use App\Services\ContentCreation\TitleCreationResult;
use App\Services\ContentCreation\TitleCreationService;
use App\Services\ContentCreation\VideoSourceProvisioner;
use Filament\Actions\Action;
use Filament\Notifications\Actions\Action as NotificationAction;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * Create-page behaviour for fast VJ title creation.
 *
 * Form state is layered as base defaults → template → staff overrides
 * (TemplateFormState); TMDB owns metadata. Defaults apply to new forms only.
 * "Create & create another" keeps the VJ and template and resets the rest.
 */
trait InteractsWithTitleQuickCreate
{
    private const NOTIFICATION_KEYS = [
        'send_push_on_save', 'push_title', 'push_body', 'push_image_url', 'push_target_platform',
        'send_email_on_save', 'email_audience_type', 'email_marketing_only', 'email_subject_override',
    ];

    private const TRANSIENT_KEYS = [
        'tmdb_search', 'tmdb_search_results', 'tmdb_selected_result', 'tmdb_formatted_data', 'tmdb_seasons_data',
        'template_key', 'template_applied', 'submission_key', 'first_source',
    ];

    private const SETTING_LABELS = [
        'category_id' => 'Category',
        'categories' => 'Additional categories',
        'is_free' => 'Free access',
        'is_premium' => 'Premium',
        'price_rent' => 'Rent price',
        'price_buy' => 'Buy price',
        'is_featured' => 'Homepage featuring',
        'download_enabled' => 'Downloads',
        'metadata_source' => 'Content source',
        'first_source.type' => 'Video source',
        'first_source.quality' => 'Quality',
        'first_source.format' => 'Format',
        'first_source.storage_target' => 'Storage',
        'first_source.processing_mode' => 'Processing',
    ];

    #[Locked]
    public ?int $retainedVjId = null;

    #[Locked]
    public ?string $retainedTemplateKey = null;

    /** Captured during create; never mass-assigned to the model. */
    protected array $quickCreateNotifications = [];

    protected ?array $quickCreateFirstSource = null;

    protected ?ResolvedTemplate $quickCreateTemplate = null;

    protected ?string $quickCreateSubmissionKey = null;

    protected ?TitleCreationResult $quickCreateResult = null;

    abstract protected function quickCreateKind(): string;

    // ------------------------------------------------------------------
    // Filling and layering
    // ------------------------------------------------------------------

    protected function afterFill(): void
    {
        $kind = $this->quickCreateKind();
        $base = TemplateSettings::toFormState(TemplateSettings::base($kind), $kind);
        foreach ($base as $path => $value) {
            data_set($this->data, $path, $value);
        }
        data_set($this->data, 'template_applied', $base);
        data_set($this->data, 'template_key', null);
        data_set($this->data, 'submission_key', (string) Str::uuid());
        data_set($this->data, 'first_source.link', null);
        // Notifications are opt-in per title and never inherited.
        data_set($this->data, 'send_push_on_save', false);
        data_set($this->data, 'send_email_on_save', false);

        if ($this->retainedTemplateKey !== null && app(ContentTemplateService::class)->resolve($this->retainedTemplateKey, $kind)) {
            $this->quickCreateTemplateSelected($this->retainedTemplateKey);
        } elseif ($this->retainedVjId !== null) {
            data_set($this->data, 'vj_id', $this->retainedVjId);
            $this->quickCreateVjSelected($this->retainedVjId);
        }
    }

    /** Optional ?title=, ?vj= (id or name) and ?template= prefill on first load. */
    protected function prefillQuickCreateFromQuery(): void
    {
        $template = request()->query('template');
        $vj = request()->query('vj');
        $title = request()->query('title');

        if (is_string($template) && $template !== '') {
            $this->quickCreateTemplateSelected($template);
        } elseif (is_string($vj) && trim($vj) !== '') {
            $model = ctype_digit($vj)
                ? VJ::query()->find((int) $vj)
                : VJ::query()->where('name', trim($vj))->orWhere('slug', Str::slug($vj))->first();
            if (! $model && ! ctype_digit($vj) && auth()->user()?->can('create', VJ::class)) {
                $model = VJ::query()->create(['name' => trim($vj), 'slug' => Str::slug($vj)]);
            }
            if ($model) {
                data_set($this->data, 'vj_id', $model->id);
                $this->quickCreateVjSelected((int) $model->id);
            } else {
                Notification::make()->warning()->title('VJ not found')->body('Choose the VJ for this title.')->send();
            }
        }
        if (is_string($title) && trim($title) !== '') {
            data_set($this->data, 'title', Str::limit(trim($title), 255, ''));
        }
    }

    public function quickCreateTemplateSelected(?string $key, bool $replaceOverrides = false): void
    {
        $kind = $this->quickCreateKind();
        if (blank($key)) {
            data_set($this->data, 'template_key', null);

            return;
        }

        $template = app(ContentTemplateService::class)->resolve($key, $kind);
        if ($template === null) {
            data_set($this->data, 'template_key', null);
            Notification::make()->warning()->title('Template unavailable')
                ->body('That template is archived or not for '.($kind === 'tv' ? 'TV shows' : 'movies').'.')->send();

            return;
        }

        data_set($this->data, 'template_key', $template->key);
        if ((int) data_get($this->data, 'vj_id') !== $template->vjId) {
            data_set($this->data, 'vj_id', $template->vjId);
        }
        $this->applyQuickCreateSettings($template->settings, $template->label(), $template->key, $replaceOverrides);
    }

    public function quickCreateVjSelected(?int $vjId): void
    {
        $kind = $this->quickCreateKind();
        $current = app(ContentTemplateService::class)->resolve(data_get($this->data, 'template_key'), $kind);

        if ($vjId === null) {
            data_set($this->data, 'template_key', null);
            $this->applyQuickCreateSettings(TemplateSettings::base($kind), 'the Standard defaults', null);

            return;
        }

        if ($current !== null && $current->vjId === $vjId) {
            return;
        }

        // A template from another VJ is incompatible: replace it (and the
        // settings it supplied) with this VJ's effective default. Staff
        // overrides are preserved and reported as conflicts.
        $default = app(ContentTemplateService::class)->effectiveDefault($vjId, $kind);
        data_set($this->data, 'template_key', $default->key);
        $this->applyQuickCreateSettings($default->settings, $default->label(), $default->key);
    }

    public function quickCreateTmdbSelected(int $tmdbId): void
    {
        $existing = app(DuplicateTitleGuard::class)->find($this->quickCreateKind(), $tmdbId, data_get($this->data, 'vj_id'));
        if ($existing) {
            Notification::make()->danger()->title('Already created for this VJ')
                ->body(new HtmlString('Open '.TitleQuickCreate::link($this->quickCreateKind(), $existing).' instead of creating a duplicate.'))
                ->persistent()->send();
        }
    }

    #[On('quick-create-replace-overrides')]
    public function replaceQuickCreateOverrides(?string $key = null): void
    {
        $current = data_get($this->data, 'template_key');
        if ($key !== null && $key === $current) {
            $this->quickCreateTemplateSelected($key, replaceOverrides: true);
        }
    }

    /** @param  array<string, mixed>  $settings */
    private function applyQuickCreateSettings(array $settings, string $label, ?string $key, bool $replaceOverrides = false): void
    {
        $kind = $this->quickCreateKind();
        $incoming = TemplateSettings::toFormState($settings, $kind);
        $current = [];
        foreach (array_keys($incoming) as $path) {
            $current[$path] = data_get($this->data, $path);
        }
        $applied = (array) data_get($this->data, 'template_applied', []);

        $result = TemplateFormState::merge($current, $applied, $incoming, $replaceOverrides);
        foreach ($result['values'] as $path => $value) {
            data_set($this->data, $path, $value);
        }
        data_set($this->data, 'template_applied', $result['applied']);

        if ($result['conflicts'] !== [] && $key !== null) {
            $fields = implode(', ', array_map(fn (string $path): string => self::SETTING_LABELS[$path] ?? $path, $result['conflicts']));
            Notification::make()->warning()
                ->title('Your edits were kept')
                ->body('You changed '.$fields.'. '.$label.' has different values.')
                ->actions([
                    NotificationAction::make('replace')
                        ->label('Use template values')
                        ->button()
                        ->dispatch('quick-create-replace-overrides', ['key' => $key])
                        ->close(),
                ])
                ->persistent()
                ->send();
        }
    }

    // ------------------------------------------------------------------
    // Creating
    // ------------------------------------------------------------------

    public function create(bool $another = false): void
    {
        $vjId = data_get($this->data, 'vj_id');
        $templateKey = data_get($this->data, 'template_key');

        try {
            app(DuplicateTitleGuard::class)->withCreationLock(
                $this->quickCreateKind(),
                data_get($this->data, 'tmdb_id'),
                $vjId,
                function () use ($another, $vjId, $templateKey): void {
                    $this->retainedVjId = $another && filled($vjId) ? (int) $vjId : null;
                    $this->retainedTemplateKey = $another && filled($templateKey) ? (string) $templateKey : null;
                    parent::create($another);
                },
            );
        } catch (LockTimeoutException) {
            Notification::make()->warning()->title('Someone is creating this title right now')
                ->body('Wait a moment, then try again. The other request will finish first.')->send();
        }
    }

    protected function afterValidate(): void
    {
        $first = (array) data_get($this->data, 'first_source', []);
        if ($this->quickCreateKind() !== 'movie' || blank($first['link'] ?? null)) {
            return;
        }

        try {
            app(VideoSourceProvisioner::class)->validate(
                new Movie(['vj_id' => data_get($this->data, 'vj_id'), 'media_type' => 'MOVIE']),
                $first,
            );
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $key => $messages) {
                $errors['data.first_source.'.(in_array($key, ['link', 'type', 'quality', 'format', 'storage_target', 'processing_mode'], true) ? $key : 'link')] = $messages;
            }
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Pull transient quick-create values out of the dehydrated data so they
     * are never mass-assigned, and enforce access rules on the server.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function extractQuickCreateData(array $data): array
    {
        $kind = $this->quickCreateKind();
        $this->quickCreateNotifications = Arr::only($data, self::NOTIFICATION_KEYS);
        $first = is_array($data['first_source'] ?? null) ? $data['first_source'] : null;
        $this->quickCreateFirstSource = $first;
        $this->quickCreateSubmissionKey = (string) (data_get($this->data, 'submission_key') ?: Str::uuid());

        $template = app(ContentTemplateService::class)->resolve(data_get($this->data, 'template_key'), $kind);
        $this->quickCreateTemplate = $template !== null && (int) ($data['vj_id'] ?? 0) === $template->vjId ? $template : null;

        $data = Arr::except($data, array_merge(self::NOTIFICATION_KEYS, self::TRANSIENT_KEYS));
        if (array_key_exists('rating', $data) && ($data['rating'] === null || $data['rating'] === '')) {
            // Unknown rating: let the column default apply instead of NULL.
            unset($data['rating']);
        }

        return TitleAccessRules::enforce($data);
    }

    protected function handleRecordCreation(array $data): Model
    {
        $kind = $this->quickCreateKind();

        try {
            return app(TitleCreationService::class)->createUnlessDuplicate(
                $kind,
                $data['tmdb_id'] ?? null,
                $data['vj_id'] ?? null,
                fn (): Model => parent::handleRecordCreation($data),
            );
        } catch (DuplicateTitleException $exception) {
            Notification::make()->danger()->title('Not created: already exists')
                ->body(new HtmlString('This TMDB title already exists for this VJ: '.TitleQuickCreate::link($kind, $exception->existing).'.'))
                ->persistent()->send();

            throw (new Halt)->rollBackDatabaseTransaction();
        }
    }

    protected function finalizeQuickCreate(): TitleCreationResult
    {
        $kind = $this->quickCreateKind();
        $first = $this->quickCreateFirstSource;

        return $this->quickCreateResult = app(TitleCreationService::class)->finalizeCreated($this->record, [
            'template' => $this->quickCreateTemplate,
            'source_settings' => (array) $first,
            'first_source' => $kind === 'movie' ? $first : null,
            'submission_key' => $this->quickCreateSubmissionKey,
            'actor_id' => auth()->id(),
        ]);
    }

    protected function getCreatedNotification(): ?Notification
    {
        $kind = $this->quickCreateKind();
        $source = $this->quickCreateResult?->source;
        $body = match (true) {
            $source === null && $kind === 'movie' => 'No video source was added.',
            $source === null => 'Seasons and episodes are imported from TMDB in the background.',
            $source->type === 'url' => 'Video source added; it activates after playback is verified.',
            default => 'Video source added; the import starts in the background.',
        };

        return Notification::make()->success()
            ->title(($kind === 'tv' ? 'TV show' : 'Movie').' created: '.$this->record->title)
            ->body($body)
            ->actions([
                NotificationAction::make('open')->label('Open')->url(static::getResource()::getUrl('edit', ['record' => $this->record])),
            ]);
    }

    // ------------------------------------------------------------------
    // Header actions
    // ------------------------------------------------------------------

    /** @return array<int, Action> */
    protected function quickCreateHeaderActions(): array
    {
        return [
            TitleEditActions::saveAsTemplate(
                $this->quickCreateKind(),
                fn (): ?int => filled(data_get($this->data, 'vj_id')) ? (int) data_get($this->data, 'vj_id') : null,
                fn (): array => TemplateSettings::fromFormState((array) $this->data, $this->quickCreateKind()),
                function (ContentTemplate $template): void {
                    // The saved values become the applied baseline, so they no
                    // longer count as overrides.
                    $kind = $this->quickCreateKind();
                    $state = [];
                    foreach (TemplateSettings::formPaths($kind) as $path) {
                        $state[$path] = data_get($this->data, $path);
                    }
                    data_set($this->data, 'template_applied', array_merge((array) data_get($this->data, 'template_applied', []), $state));
                    if ($template->supportsKind($kind)) {
                        data_set($this->data, 'template_key', 'tpl:'.$template->id);
                    }
                },
            ),
            Action::make('startFresh')
                ->label('Start fresh')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->visible(fn (): bool => filled(data_get($this->data, 'vj_id')) || filled(data_get($this->data, 'template_key')))
                ->action(function (): void {
                    $this->retainedVjId = null;
                    $this->retainedTemplateKey = null;
                    $this->fillForm();
                }),
        ];
    }
}
