<?php

namespace App\Filament\Resources\PlayerIntroResource\Pages;

use App\Filament\Resources\PlayerIntroResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditPlayerIntro extends EditRecord
{
    protected static string $resource = PlayerIntroResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\DeleteAction::make()];
    }
}
