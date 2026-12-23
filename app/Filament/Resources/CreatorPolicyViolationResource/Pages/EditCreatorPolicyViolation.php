<?php

namespace App\Filament\Resources\CreatorPolicyViolationResource\Pages;

use App\Filament\Resources\CreatorPolicyViolationResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditCreatorPolicyViolation extends EditRecord
{
    protected static string $resource = CreatorPolicyViolationResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }
}
