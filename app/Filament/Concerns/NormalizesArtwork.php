<?php

namespace App\Filament\Concerns;

trait NormalizesArtwork
{
    protected function normalizeArtwork(array $data): array
    {
        foreach (['thumbnail', 'backdrop'] as $field) {
            $value = $data[$field] ?? null;
            if (is_array($value)) {
                $value = array_values($value)[0] ?? null;
            }
            $data[$field] = filled($data[$field.'_url'] ?? null) ? trim($data[$field.'_url']) : ($value ?: null);
            unset($data[$field.'_url']);
        }

        return $data;
    }
}
