<?php

namespace App\Filament\Resources\CreatorProcessingAddonResource\Pages;

use App\Filament\Resources\CreatorProcessingAddonResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditCreatorProcessingAddon extends EditRecord
{
    protected static string $resource = CreatorProcessingAddonResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }
}
