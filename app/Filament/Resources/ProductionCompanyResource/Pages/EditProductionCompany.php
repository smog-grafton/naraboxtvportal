<?php

namespace App\Filament\Resources\ProductionCompanyResource\Pages;

use App\Filament\Resources\ProductionCompanyResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditProductionCompany extends EditRecord
{
    protected static string $resource = ProductionCompanyResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }
}
