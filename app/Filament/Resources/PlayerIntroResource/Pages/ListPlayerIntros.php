<?php

namespace App\Filament\Resources\PlayerIntroResource\Pages;

use App\Filament\Resources\PlayerIntroResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListPlayerIntros extends ListRecords
{
    protected static string $resource = PlayerIntroResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
