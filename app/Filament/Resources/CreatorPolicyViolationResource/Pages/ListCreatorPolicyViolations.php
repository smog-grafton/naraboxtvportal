<?php

namespace App\Filament\Resources\CreatorPolicyViolationResource\Pages;

use App\Filament\Resources\CreatorPolicyViolationResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListCreatorPolicyViolations extends ListRecords
{
    protected static string $resource = CreatorPolicyViolationResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
