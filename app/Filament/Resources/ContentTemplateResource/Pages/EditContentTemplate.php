<?php

namespace App\Filament\Resources\ContentTemplateResource\Pages;

use App\Filament\Resources\ContentTemplateResource;
use App\Services\ContentCreation\ContentTemplateService;
use App\Services\ContentCreation\TemplateSettings;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditContentTemplate extends EditRecord
{
    protected static string $resource = ContentTemplateResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['settings'] = array_merge(TemplateSettings::base('tv'), (array) ($data['settings'] ?? []));

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return app(ContentTemplateService::class)->save([
                'vj_id' => (int) $record->vj_id,
                'name' => (string) ($data['name'] ?? ''),
                'scope' => (string) ($data['scope'] ?? ''),
                'settings' => (array) ($data['settings'] ?? []),
                'is_default' => (bool) ($data['is_default'] ?? false),
            ], auth()->user(), $record);
        } catch (ValidationException $exception) {
            throw ContentTemplateResource::formValidationException($exception);
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
