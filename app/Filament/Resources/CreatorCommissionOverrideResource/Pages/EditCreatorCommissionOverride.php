<?php

namespace App\Filament\Resources\CreatorCommissionOverrideResource\Pages;

use App\Filament\Resources\CreatorCommissionOverrideResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditCreatorCommissionOverride extends EditRecord
{
    protected static string $resource = CreatorCommissionOverrideResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }
}
