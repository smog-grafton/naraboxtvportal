<?php

namespace App\Http\Controllers\Api\Creator;

use App\Models\Actor;
use App\Models\CatalogCollection;
use App\Models\Category;
use App\Models\Country;
use App\Models\Genre;
use App\Models\ProductionCompany;
use App\Models\SubscriptionPlan;
use App\Services\CreatorAccessService;
use App\Services\CreatorMediaProcessingPolicy;
use App\Services\CreatorProgramService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CreatorFormOptionsController extends CreatorBaseController
{
    public function __construct(
        private readonly CreatorAccessService $access,
        private readonly CreatorMediaProcessingPolicy $mediaPolicy,
        private readonly CreatorProgramService $program,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->access->workspace($user)) {
            return $this->notCreator();
        }

        $profiles = collect([$user->vjProfile, $user->mediaLibraryProfile])
            ->filter()
            ->map(fn ($profile) => [
                'type' => $profile instanceof \App\Models\VJ ? 'vj' : 'media_library',
                'id' => $profile->id,
                'name' => $profile->name,
                'verified' => (bool) $profile->is_verified,
            ])
            ->values();
        $limits = $this->program->priceLimits();
        $processing = $this->mediaPolicy->publicConfiguration($user);

        return response()->json([
            'success' => true,
            'data' => [
                'genres' => Genre::query()->select('id', 'name', 'slug')->orderBy('name')->get(),
                'categories' => Category::query()->select('id', 'name', 'slug')->orderBy('name')->get(),
                'actors' => Actor::query()->select('id', 'name', 'image')->orderBy('name')->limit(1000)->get(),
                'subscription_plans' => SubscriptionPlan::query()
                    ->where('is_active', true)
                    ->select('id', 'name', 'slug', 'description', 'duration_days', 'price')
                    ->orderBy('sort_order')
                    ->get(),
                'managed_profiles' => $profiles,
                'countries' => Country::query()->where('is_active', true)->orderBy('name')->get(['code', 'name', 'region']),
                'catalog_collections' => CatalogCollection::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'slug', 'description']),
                'production_companies' => ProductionCompany::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'slug', 'country_code']),
                'languages' => config('creator.languages', []),
                'content_ratings' => config('creator.content_ratings', []),
                'source_methods' => [
                    ['value' => 'local', 'label' => 'Upload from this device', 'enabled' => true],
                    ['value' => 'telegram', 'label' => 'Telegram post link', 'enabled' => true],
                    ['value' => 'remote', 'label' => 'Direct download URL', 'enabled' => true],
                ],
                'storage_targets' => collect(config('storage_targets.targets', []))
                    ->map(fn (array $target, string $key) => [
                        'value' => $key,
                        'label' => (string) ($target['label'] ?? $key),
                        'provider' => $target['provider'] ?? null,
                        'bucket' => $target['bucket'] ?? null,
                        'enabled' => (bool) ($target['enabled'] ?? false),
                        'writable' => (bool) ($target['writable'] ?? false),
                        'recommended' => $key === 'r2_nbx',
                    ])
                    ->prepend([
                        'value' => 'auto',
                        'label' => 'Automatic',
                        'provider' => 'auto',
                        'bucket' => null,
                        'enabled' => true,
                        'writable' => true,
                        'recommended' => true,
                    ])
                    ->values(),
                'video' => [
                    'max_upload_bytes' => $this->mediaPolicy->maximumSourceBytes($user),
                    'allowed_extensions' => config('creator.allowed_video_extensions', []),
                    'allowed_mimes' => config('creator.allowed_video_mimes', []),
                    // The portal displays this single free-tier profile. The
                    // server remains authoritative even when a stale client
                    // tries to send a different processing_profile field.
                    'creator_processing' => $processing,
                    'processing_profiles' => [[
                        'value' => $this->mediaPolicy->effectiveProcessing($user)['mode'],
                        'label' => $processing['profile_label'],
                        'max_resolution' => $processing['maximum_resolution'],
                        'hls' => [],
                    ]],
                ],
                'subtitles' => [
                    'allowed_extensions' => config('creator.subtitle_extensions', []),
                    'max_upload_bytes' => 10 * 1024 * 1024,
                ],
                'monetization' => [
                    'currency' => 'UGX',
                    'can_request' => $this->access->canMonetize($user),
                    'rent' => array_merge(config('creator.rent'), $limits['rent']),
                    'purchase' => array_merge(config('creator.purchase'), $limits['purchase']),
                    'creator_plan' => $this->program->currentPlanPayload($user),
                    'requires_admin_approval' => true,
                ],
                'permissions' => [
                    'can_create_drafts' => $this->access->canSubmitDrafts($user),
                    'can_publish' => $this->access->canPublish($user),
                    'can_monetize' => $this->access->canMonetize($user),
                    'can_withdraw' => $this->access->canWithdraw($user),
                ],
            ],
        ]);
    }
}
