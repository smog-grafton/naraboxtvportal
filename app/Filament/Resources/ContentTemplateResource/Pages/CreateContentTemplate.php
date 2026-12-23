<?php

namespace App\Filament\Resources\ContentTemplateResource\Pages;

use App\Filament\Resources\ContentTemplateResource;
use App\Services\ContentCreation\ContentTemplateService;
use App\Services\ContentCreation\TemplateSettings;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateContentTemplate extends CreateRecord
{
    protected static string $resource = ContentTemplateResource::class;

    protected function afterFill(): void
    {
        $vjId = request()->integer('vj') ?: null;
        $this->form->fill([
            'vj_id' => $vjId,
            'scope' => 'both',
            'is_default' => false,
            'settings' => TemplateSettings::base('tv'),
        ]);
    }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(ContentTemplateService::class)->save([
                'vj_id' => (int) ($data['vj_id'] ?? 0),
                'name' => (string) ($data['name'] ?? ''),
                'scope' => (string) ($data['scope'] ?? ''),
                'settings' => (array) ($data['settings'] ?? []),
                'is_default' => (bool) ($data['is_default'] ?? false),
            ], auth()->user());
        } catch (ValidationException $exception) {
            throw ContentTemplateResource::formValidationException($exception);
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
