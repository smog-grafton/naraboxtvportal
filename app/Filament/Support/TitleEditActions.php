<?php

namespace App\Filament\Support;

use App\Filament\Resources\ContentTemplateResource;
use App\Models\ContentEnrichment;
use App\Models\ContentTemplate;
use App\Models\Movie;
use App\Models\TVShow;
use App\Services\ContentCreation\ContentTemplateService;
use App\Services\ContentCreation\SourceDefaults;
use App\Services\ContentCreation\TemplateSettings;
use App\Services\ContentCreation\TitleEnrichmentService;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/** Header actions shared by the movie and TV show create/edit pages. */
final class TitleEditActions
{
    /**
     * "Save as template" for unsaved create forms and existing titles. It
     * asks only for name, scope and default, and stores allowlisted settings.
     *
     * @param  callable(): ?int  $vjId
     * @param  callable(): array<string, mixed>  $settings
     * @param  (callable(ContentTemplate): void)|null  $saved
     */
    public static function saveAsTemplate(string $kind, callable $vjId, callable $settings, ?callable $saved = null): Action
    {
        return Action::make('saveAsTemplate')
            ->label('Save as template')
            ->icon('heroicon-o-bookmark-square')
            ->color('gray')
            ->visible(fn (): bool => ContentTemplateResource::canCreate())
            ->form([
                Forms\Components\TextInput::make('name')->required()->maxLength(120)->placeholder('Free, Special …'),
                Forms\Components\Select::make('scope')->label('Use for')->options(ContentTemplate::SCOPES)
                    ->default($kind === 'tv' ? ContentTemplate::SCOPE_TV : ContentTemplate::SCOPE_MOVIE)->required(),
                Forms\Components\Toggle::make('is_default')->label('Make it this VJ\'s default'),
            ])
            ->modalDescription('Saves the access, pricing, featuring, download, category and video-source settings. Title details, links and notifications are never saved.')
            ->action(function (array $data, Action $action) use ($vjId, $settings, $saved): void {
                $vj = $vjId();
                if ($vj === null) {
                    Notification::make()->warning()->title('Choose a VJ first')->send();
                    $action->halt();
                }

                try {
                    $template = app(ContentTemplateService::class)->save([
                        'vj_id' => $vj,
                        'name' => (string) $data['name'],
                        'scope' => (string) $data['scope'],
                        'settings' => $settings(),
                        'is_default' => (bool) ($data['is_default'] ?? false),
                    ], auth()->user());
                } catch (ValidationException $exception) {
                    Notification::make()->danger()->title('Template not saved')
                        ->body(collect($exception->errors())->flatten()->implode(' '))->send();
                    $action->halt();

                    return;
                }

                if ($saved) {
                    $saved($template);
                }
                Notification::make()->success()->title('Template “'.$template->name.'” saved')->send();
            });
    }

    /**
     * Template settings of an existing title: its current form values for
     * access/featuring/category, and its stored source-defaults snapshot.
     *
     * @param  array<string, mixed>  $formData
     * @return array<string, mixed>
     */
    public static function settingsFromTitle(Model $title, array $formData, string $kind): array
    {
        $settings = TemplateSettings::fromFormState($formData, $kind);
        foreach (TemplateSettings::SOURCE_KEYS as $key) {
            unset($settings[$key]);
        }
        $snapshot = app(SourceDefaults::class)->forOwner($title);

        return $settings + [
            'source_type' => $snapshot['type'],
            'source_quality' => $snapshot['quality'],
            'source_format' => $snapshot['format'],
            'source_storage_target' => $snapshot['storage_target'],
            'source_processing_mode' => $snapshot['processing_mode'],
        ];
    }

    /** @param  callable(): (Movie|TVShow)  $record */
    public static function retryEnrichment(callable $record): Action
    {
        return Action::make('retryEnrichment')
            ->label(function () use ($record): string {
                $status = $record()->enrichment?->status;

                return match ($status) {
                    ContentEnrichment::STATUS_PENDING => 'TMDB enrichment queued',
                    ContentEnrichment::STATUS_RUNNING => 'TMDB enrichment running',
                    ContentEnrichment::STATUS_FAILED => 'Retry TMDB enrichment',
                    default => 'Run TMDB enrichment',
                };
            })
            ->icon('heroicon-o-sparkles')
            ->color(fn (): string => $record()->enrichment?->status === ContentEnrichment::STATUS_FAILED ? 'danger' : 'gray')
            ->visible(fn (): bool => (bool) $record()->tmdb_id)
            ->requiresConfirmation()
            ->modalHeading('TMDB enrichment')
            ->modalDescription(function () use ($record): string {
                $enrichment = $record()->enrichment;
                if ($enrichment === null) {
                    return 'Fetch artwork, actor portraits, crew, trailers, keywords'.($record() instanceof TVShow ? ', seasons and episodes' : '').' from TMDB in the background. Only blank fields are filled; your edits are kept.';
                }

                $text = 'Status: '.$enrichment->status.' (attempt '.$enrichment->attempts.').';
                if ($enrichment->last_error) {
                    $text .= ' Last error: '.$enrichment->last_error;
                }

                return $text.' Running it again only fills blanks and never removes your edits.';
            })
            ->action(function () use ($record): void {
                $title = $record();
                app(TitleEnrichmentService::class)->queue($title, [], manual: true);
                $title->unsetRelation('enrichment');
                Notification::make()->success()->title('TMDB enrichment queued')->send();
            });
    }
}
