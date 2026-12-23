<?php

namespace App\Filament\Resources\CreatorAssistanceServiceResource\Pages;

use App\Filament\Resources\CreatorAssistanceServiceResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListCreatorAssistanceServices extends ListRecords
{
    protected static string $resource = CreatorAssistanceServiceResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
