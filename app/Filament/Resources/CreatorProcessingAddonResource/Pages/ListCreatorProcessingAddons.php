<?php

namespace App\Filament\Resources\CreatorProcessingAddonResource\Pages;

use App\Filament\Resources\CreatorProcessingAddonResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListCreatorProcessingAddons extends ListRecords
{
    protected static string $resource = CreatorProcessingAddonResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
