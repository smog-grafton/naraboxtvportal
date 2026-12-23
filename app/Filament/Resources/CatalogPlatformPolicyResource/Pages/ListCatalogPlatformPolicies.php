<?php

namespace App\Filament\Resources\CatalogPlatformPolicyResource\Pages;

use App\Filament\Resources\CatalogPlatformPolicyResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListCatalogPlatformPolicies extends ListRecords
{
    protected static string $resource = CatalogPlatformPolicyResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
