<?php

namespace App\Filament\Forms;

use App\Services\Storage\LaravelAssetUrlResolver;
use Filament\Tables\Columns\ImageColumn;

class PublicMediaColumn extends ImageColumn
{
    public function getImageUrl(?string $state = null): ?string
    {
        return app(LaravelAssetUrlResolver::class)->publicUrl($state);
    }
}
