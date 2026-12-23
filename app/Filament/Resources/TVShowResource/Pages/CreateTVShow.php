<?php

namespace App\Filament\Resources\TVShowResource\Pages;

use App\Filament\Concerns\InteractsWithTitleQuickCreate;
use App\Filament\Resources\TVShowResource;
use App\Models\PushNotification;
use App\Services\CampaignService;
use App\Services\PushNotificationService;
use Filament\Resources\Pages\CreateRecord;

class CreateTVShow extends CreateRecord
{
    use \App\Filament\Concerns\NormalizesArtwork;
    use InteractsWithTitleQuickCreate;

    protected static string $resource = TVShowResource::class;

    /** The show, its relationships and source-defaults snapshot commit together. */
    protected ?bool $hasDatabaseTransactions = true;

    protected function quickCreateKind(): string
    {
        return 'tv';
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
        // The VJ Translated marker is kept in the categories pivot after the
        // relationships are saved (see TitleCreationService::finalizeCreated).
        $data = $this->extractQuickCreateData($data);
        $data = $this->normalizeArtwork($data);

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
        // Snapshot of episode source defaults; cast, crew, trailers, seasons
        // and episodes are imported by the queued TMDB enrichment.
        $this->finalizeQuickCreate();

        $tvShow = $this->record;
        $choices = $this->quickCreateNotifications;

        if (! empty($choices['send_push_on_save'])) {
            $notification = PushNotification::create([
                'title' => ($choices['push_title'] ?? null) ?: $tvShow->title,
                'body' => ($choices['push_body'] ?? null) ?: 'New TV show added: '.$tvShow->title,
                'image_url' => $choices['push_image_url'] ?? null,
                'deep_link' => 'app://tv-show/'.$tvShow->id,
                'target_platform' => $choices['push_target_platform'] ?? 'all',
                'target_audience' => 'all',
                'provider' => 'default',
                'notification_type' => 'marketing',
                'status' => 'queued',
            ]);

            PushNotificationService::send($notification);
        }

        if (! empty($choices['send_email_on_save']) && $tvShow->is_active && ($tvShow->content_status ?? 'published') === 'published') {
            app(CampaignService::class)->queueTemplateCampaign(
                name: ($choices['email_subject_override'] ?? null) ?: ('New TV show: '.$tvShow->title),
                templateName: 'new_show_added',
                templateData: [
                    'show_title' => $tvShow->title,
                    'watch_url' => rtrim((string) config('app.url'), '/').'/tv-shows/'.$tvShow->id,
                    'created_at' => now(),
                ],
                audienceType: $choices['email_audience_type'] ?? 'selected_users',
                sendToAll: ($choices['email_audience_type'] ?? 'selected_users') === 'selected_users',
                marketingOnly: (bool) ($choices['email_marketing_only'] ?? true),
            );
        }
    }
}
