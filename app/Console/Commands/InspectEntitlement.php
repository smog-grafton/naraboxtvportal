<?php

namespace App\Console\Commands;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\TVShow;
use App\Models\User;
use App\Services\DeviceAccessPolicy;
use App\Services\MediaAccessService;
use Illuminate\Console\Command;

class InspectEntitlement extends Command
{
    protected $signature = 'entitlement:inspect
        {user_id : Numeric account ID only; no email or phone lookup is supported}
        {content_type : MOVIE, TV_SHOW, or EPISODE}
        {content_id : Numeric content ID}';

    protected $description = 'Print a sanitized, read-only entitlement decision for support diagnostics';

    public function handle(MediaAccessService $access, DeviceAccessPolicy $devices): int
    {
        $user = User::query()->find($this->argument('user_id'));
        if (! $user) {
            $this->components->error('User not found.');

            return self::FAILURE;
        }

        $contentType = strtoupper(str_replace('-', '_', (string) $this->argument('content_type')));
        $content = match ($contentType) {
            'MOVIE' => Movie::query()->find($this->argument('content_id')),
            'TV_SHOW', 'TVSHOW', 'SERIES' => TVShow::query()->find($this->argument('content_id')),
            'EPISODE' => Episode::query()->find($this->argument('content_id')),
            default => null,
        };

        if (! $content) {
            $this->components->error('Content not found.');

            return self::FAILURE;
        }

        $media = $access->resolveMedia($content);
        if (! $media) {
            $this->components->error('The content has no entitlement parent.');

            return self::FAILURE;
        }

        $media->loadMissing('monetizationSetting');
        $setting = $media->getRelation('monetizationSetting');
        $subscription = $devices->subscription($user);
        $decision = $access->evaluate($media, $user);

        $this->line(json_encode([
            'user_id' => $user->id,
            'requested_content_type' => $contentType,
            'requested_content_id' => $content->getKey(),
            'entitlement_content_type' => $media instanceof Movie ? 'MOVIE' : 'TV_SHOW',
            'entitlement_content_id' => $media->getKey(),
            'content' => [
                'is_free' => (bool) $media->is_free,
                'is_premium' => (bool) $media->is_premium,
                'can_rent' => ! empty($media->price_rent),
                'can_buy' => ! empty($media->price_buy),
            ],
            'subscription' => [
                'id' => $subscription?->id,
                'status' => $subscription?->status,
                'plan_id' => $subscription?->subscription_plan_id,
                'expires_at' => $subscription?->expires_at?->toIso8601String(),
                'shared' => $subscription?->user_id !== null && $subscription->user_id !== $user->id,
            ],
            'content_plan_mapping' => $setting ? [
                'status' => $setting->status,
                'subscription_enabled' => (bool) $setting->subscription_enabled,
                'subscription_plan_ids' => $setting->subscription_plan_ids ?? [],
            ] : null,
            'decision' => collect($decision)->except('http_status')->all(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
