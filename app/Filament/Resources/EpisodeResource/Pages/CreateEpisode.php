<?php

namespace App\Filament\Resources\EpisodeResource\Pages;

use App\Filament\Resources\EpisodeResource;
use App\Filament\Support\EpisodeSourceActions;
use App\Services\CampaignService;
use Filament\Resources\Pages\CreateRecord;

class CreateEpisode extends CreateRecord
{
    protected static string $resource = EpisodeResource::class;

    /** The episode and its pending first source commit together. */
    protected ?bool $hasDatabaseTransactions = true;

    protected ?array $firstSource = null;

    protected function afterFill(): void
    {
        data_set($this->data, 'first_source', EpisodeSourceActions::defaults(null));
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->firstSource = is_array($data['first_source'] ?? null) ? $data['first_source'] : null;
        unset($data['first_source']);

        return $data;
    }

    protected function afterCreate(): void
    {
        if ($this->firstSource !== null) {
            EpisodeSourceActions::reserve($this->record, $this->firstSource, 'episode_create');
        }

        $formState = $this->form->getState();
        if ($this->record->is_active && !empty($formState['send_email_on_save'])) {
            app(CampaignService::class)->queueTemplateCampaign(
                name: 'New episode: ' . $this->record->title,
                templateName: 'new_episode_added',
                templateData: [
                    'episode_title' => $this->record->title,
                    'watch_url' => rtrim((string) config('app.url'), '/') . '/watch/show/' . $this->record->season?->tv_show_id,
                    'created_at' => now(),
                ],
            );
        }
    }
}
