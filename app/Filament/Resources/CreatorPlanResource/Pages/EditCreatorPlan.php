<?php

namespace App\Filament\Resources\CreatorPlanResource\Pages;

use App\Filament\Resources\CreatorPlanResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditCreatorPlan extends EditRecord
{
    protected static string $resource = CreatorPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }
}
