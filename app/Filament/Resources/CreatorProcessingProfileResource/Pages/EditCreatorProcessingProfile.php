<?php

namespace App\Filament\Resources\CreatorProcessingProfileResource\Pages;

use App\Filament\Resources\CreatorProcessingProfileResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditCreatorProcessingProfile extends EditRecord
{
    protected static string $resource = CreatorProcessingProfileResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }
}
