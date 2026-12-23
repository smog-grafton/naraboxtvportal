<?php

namespace App\Filament\Resources\CreatorProcessingProfileResource\Pages;

use App\Filament\Resources\CreatorProcessingProfileResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListCreatorProcessingProfiles extends ListRecords
{
    protected static string $resource = CreatorProcessingProfileResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
