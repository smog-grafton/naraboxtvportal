<?php

namespace App\Filament\Resources\CreatorProgramSettingResource\Pages;

use App\Filament\Resources\CreatorProgramSettingResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditCreatorProgramSetting extends EditRecord
{
    protected static string $resource = CreatorProgramSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }
}
