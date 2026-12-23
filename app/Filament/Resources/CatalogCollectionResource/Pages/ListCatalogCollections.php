<?php

namespace App\Filament\Resources\CatalogCollectionResource\Pages;

use App\Filament\Resources\CatalogCollectionResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListCatalogCollections extends ListRecords
{
    protected static string $resource = CatalogCollectionResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
