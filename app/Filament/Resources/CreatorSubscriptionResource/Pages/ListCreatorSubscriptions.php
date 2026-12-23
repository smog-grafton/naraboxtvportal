<?php

namespace App\Filament\Resources\CreatorSubscriptionResource\Pages;

use App\Filament\Resources\CreatorSubscriptionResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListCreatorSubscriptions extends ListRecords
{
    protected static string $resource = CreatorSubscriptionResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
