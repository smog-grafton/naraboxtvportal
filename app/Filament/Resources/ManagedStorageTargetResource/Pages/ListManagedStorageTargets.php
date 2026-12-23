<?php

namespace App\Filament\Resources\ManagedStorageTargetResource\Pages;

use App\Filament\Resources\ManagedStorageTargetResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListManagedStorageTargets extends ListRecords
{
    protected static string $resource = ManagedStorageTargetResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
