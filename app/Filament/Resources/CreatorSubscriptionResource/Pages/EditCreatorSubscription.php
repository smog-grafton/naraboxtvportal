<?php

namespace App\Filament\Resources\CreatorSubscriptionResource\Pages;

use App\Filament\Resources\CreatorSubscriptionResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditCreatorSubscription extends EditRecord
{
    protected static string $resource = CreatorSubscriptionResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }
}
