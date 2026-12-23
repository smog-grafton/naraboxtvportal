<?php

namespace App\Services\ContentCreation;

/**
 * A template ready to apply: either a saved row ("tpl:{id}") or the computed
 * Standard fallback every VJ has without a saved row ("std:{vjId}").
 */
final class ResolvedTemplate
{
    /** @param  array<string, mixed>  $settings */
    public function __construct(
        public readonly string $key,
        public readonly int $vjId,
        public readonly string $vjName,
        public readonly string $name,
        public readonly string $scope,
        public readonly array $settings,
        public readonly ?int $templateId,
        public readonly bool $isDefault,
    ) {}

    public function label(): string
    {
        return $this->vjName.' / '.$this->name.($this->isDefault ? ' (default)' : '');
    }

    public function isComputed(): bool
    {
        return $this->templateId === null;
    }
}
