<?php

namespace App\Filament\Resources\CreatorAssistanceServiceResource\Pages;

use App\Filament\Resources\CreatorAssistanceServiceResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditCreatorAssistanceService extends EditRecord
{
    protected static string $resource = CreatorAssistanceServiceResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }
}
