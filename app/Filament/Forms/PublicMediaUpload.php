<?php

namespace App\Filament\Forms;

use App\Services\Storage\LaravelAssetUrlResolver;
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Facades\URL;

/** Public artwork supports both legacy keys and complete provider URLs. */
class PublicMediaUpload extends FileUpload
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->disk('public')->visibility('public')->fetchFileInformation(false);
        $this->getUploadedFileUsing(static function (string $file): array {
            return [
                'name' => basename(parse_url($file, PHP_URL_PATH) ?: $file),
                'size' => 0,
                'type' => null,
                // FilePond fetches previews. Same-origin signed reads avoid
                // requiring every legacy/current CDN to share CORS settings.
                'url' => URL::temporarySignedRoute('admin.media-preview', now()->addHour(), ['value' => $file]),
            ];
        });
    }
}
