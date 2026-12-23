<?php

namespace App\Filament\Resources\ProductionCompanyResource\Pages;

use App\Filament\Resources\ProductionCompanyResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListProductionCompanies extends ListRecords
{
    protected static string $resource = ProductionCompanyResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
