<?php

namespace App\Filament\Support;

use App\Services\ContentCreation\TemplateSettings;
use App\Services\Media\TelegramProcessingProfile;
use App\Services\Storage\StorageTargetRegistry;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Forms\Set;

/**
 * Source-setting controls shared by templates and the quick-create form.
 * Only controls relevant to the chosen provider are shown, and RF is always
 * derived from the canonical preset mapping (displayed, never typed here).
 */
final class SourceSettingsFields
{
    /**
     * @param  array{type: string, quality: string, format: string, storage_target: string, processing_mode: string}  $names
     * @return array<int, Forms\Components\Component>
     */
    public static function make(array $names, ?string $linkName = null): array
    {
        $isTelescope = fn (Get $get): bool => in_array($get($names['type']), ['telescope', 'telescope_remote_url'], true);

        return [
            Forms\Components\Select::make($names['type'])
                ->label('Video source')
                ->options(TemplateSettings::LINK_SOURCE_TYPES)
                ->native(false)
                ->selectablePlaceholder(false)
                ->live()
                ->afterStateUpdated(function (?string $state, Get $get, Set $set) use ($names, $linkName): void {
                    // Remote URLs are usually already compressed, so they start
                    // on Direct Transfer (fastest, no re-encode). Telegram
                    // imports cannot use Direct Transfer.
                    if ($state === 'telescope_remote_url') {
                        $set($names['processing_mode'], 'direct_transfer');
                    } elseif ($state === 'telescope' && $get($names['processing_mode']) === 'direct_transfer') {
                        $set($names['processing_mode'], '720p_compact');
                    }
                    if ($linkName !== null) {
                        $link = (string) $get($linkName);
                        $isTelegram = \App\Support\Media\TelegramMessageLink::looksLikeTelegram($link);
                        // Never carry a Telegram link into a public URL field (or
                        // an HTTP URL into the Telegram field).
                        if ($link !== '' && (($state === 'telescope') !== $isTelegram)) {
                            $set($linkName, null);
                        }
                    }
                }),
            Forms\Components\Select::make($names['quality'])
                ->label('Quality')
                ->options(array_combine(TemplateSettings::QUALITIES, TemplateSettings::QUALITIES))
                ->native(false)
                ->selectablePlaceholder(false),
            Forms\Components\Select::make($names['format'])
                ->label('Format')
                ->options(array_combine(TemplateSettings::FORMATS, array_map('strtoupper', TemplateSettings::FORMATS)))
                ->native(false)
                ->selectablePlaceholder(false),
            Forms\Components\Select::make($names['storage_target'])
                ->label('Storage')
                ->options(fn () => app(StorageTargetRegistry::class)->selectOptions())
                ->native(false)
                ->selectablePlaceholder(false)
                ->visible($isTelescope),
            Forms\Components\Select::make($names['processing_mode'])
                ->label('Processing')
                ->options(fn (Get $get): array => array_filter(
                    TelegramProcessingProfile::MODES,
                    fn (string $mode): bool => $mode !== 'custom' && ($mode !== 'direct_transfer' || $get($names['type']) === 'telescope_remote_url'),
                    ARRAY_FILTER_USE_KEY,
                ))
                ->native(false)
                ->selectablePlaceholder(false)
                ->live()
                ->visible($isTelescope)
                ->helperText(function (Get $get) use ($names): string {
                    $rf = TemplateSettings::rfForMode($get($names['processing_mode']));

                    return $rf ? 'RF '.$rf.' (from the preset). Display dimensions are never ignored on a fresh import.' : 'No re-encode quality factor for this preset.';
                }),
        ];
    }
}
