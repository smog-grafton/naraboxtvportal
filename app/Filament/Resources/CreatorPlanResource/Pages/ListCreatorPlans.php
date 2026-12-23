<?php

namespace App\Filament\Resources\CreatorPlanResource\Pages;

use App\Filament\Resources\CreatorPlanResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListCreatorPlans extends ListRecords
{
    protected static string $resource = CreatorPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
