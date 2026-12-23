<?php

namespace App\Filament\Resources\CreatorAssistanceRequestResource\Pages;

use App\Filament\Resources\CreatorAssistanceRequestResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListCreatorAssistanceRequests extends ListRecords
{
    protected static string $resource = CreatorAssistanceRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
