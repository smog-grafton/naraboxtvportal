<?php

namespace App\Filament\Resources\MovieResource\Pages;

use App\Filament\Concerns\InteractsWithTitleQuickCreate;
use App\Filament\Resources\MovieResource;
use App\Models\PushNotification;
use App\Services\CampaignService;
use App\Services\PushNotificationService;
use Filament\Resources\Pages\CreateRecord;

class CreateMovie extends CreateRecord
{
    use \App\Filament\Concerns\NormalizesArtwork;
    use InteractsWithTitleQuickCreate;

    protected static string $resource = MovieResource::class;

    /** The movie, its relationships, snapshot and pending source commit together. */
    protected ?bool $hasDatabaseTransactions = true;

    protected function quickCreateKind(): string
    {
        return 'movie';
    }

    public function mount(): void
    {
        parent::mount();
        $this->prefillQuickCreateFromQuery();
    }

    protected function getHeaderActions(): array
    {
        return $this->quickCreateHeaderActions();
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data = $this->extractQuickCreateData($data);
        $data = $this->normalizeArtwork($data);
        $data['media_type'] = 'MOVIE';

        $intended = ($data['is_active'] ?? true) && ($data['content_status'] ?? 'published') === 'published';
        $data['submission_origin'] = 'administrator';
        $data['is_active'] = false;
        $data['publication_status'] = $intended ? 'awaiting_source' : 'held';
        $data['publish_status'] = 'draft';
        $data['editorial_status'] = $intended ? 'approved' : 'not_submitted';
        $data['published_at'] = null;

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->record, 'focusRelations' => 1]);
    }

    protected function afterCreate(): void
    {
        // Template snapshot, first video source and TMDB enrichment. External
        // work (Teletyde, TMDB downloads) is queued after commit.
        $this->finalizeQuickCreate();

        $movie = $this->record;
        $choices = $this->quickCreateNotifications;

        // Optional, explicitly chosen per title (off by default).
        if (! empty($choices['send_push_on_save'])) {
            $notification = PushNotification::create([
                'title' => ($choices['push_title'] ?? null) ?: $movie->title,
                'body' => ($choices['push_body'] ?? null) ?: 'New movie added: '.$movie->title,
                'image_url' => $choices['push_image_url'] ?? null,
                'deep_link' => 'app://movie/'.$movie->id,
                'target_platform' => $choices['push_target_platform'] ?? 'all',
                'target_audience' => 'all',
                'provider' => 'default',
                'notification_type' => 'marketing',
                'status' => 'queued',
            ]);

            PushNotificationService::send($notification);
        }

        if (! empty($choices['send_email_on_save']) && $movie->is_active && ($movie->content_status ?? 'published') === 'published') {
            app(CampaignService::class)->queueTemplateCampaign(
                name: ($choices['email_subject_override'] ?? null) ?: ('New movie: '.$movie->title),
                templateName: 'new_movie_added',
                templateData: [
                    'movie_title' => $movie->title,
                    'watch_url' => rtrim((string) config('app.url'), '/').'/movies/'.$movie->id,
                    'created_at' => now(),
                ],
                audienceType: $choices['email_audience_type'] ?? 'selected_users',
                sendToAll: ($choices['email_audience_type'] ?? 'selected_users') === 'selected_users',
                marketingOnly: (bool) ($choices['email_marketing_only'] ?? true),
            );
        }
    }
}
