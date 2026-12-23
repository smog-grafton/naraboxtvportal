<?php

namespace App\Filament\Resources\ContentTemplateResource\Pages;

use App\Filament\Resources\ContentTemplateResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListContentTemplates extends ListRecords
{
    protected static string $resource = ContentTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
