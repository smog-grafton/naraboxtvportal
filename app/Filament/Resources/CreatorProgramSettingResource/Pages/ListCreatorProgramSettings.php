<?php

namespace App\Filament\Resources\CreatorProgramSettingResource\Pages;

use App\Filament\Resources\CreatorProgramSettingResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListCreatorProgramSettings extends ListRecords
{
    protected static string $resource = CreatorProgramSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
