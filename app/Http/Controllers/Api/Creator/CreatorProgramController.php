<?php

namespace App\Http\Controllers\Api\Creator;

use App\Models\CreatorAssistanceRequest;
use App\Models\CreatorAssistanceService;
use App\Models\CreatorContentSubmission;
use App\Models\CreatorPlan;
use App\Models\CreatorPolicyViolation;
use App\Models\CreatorProcessingAddon;
use App\Models\Movie;
use App\Models\TVShow;
use App\Services\CreatorProgramService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CreatorProgramController extends CreatorBaseController
{
    public function __construct(private readonly CreatorProgramService $program) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->creatorAccessAllowed($user)) {
            return $this->notCreator();
        }

        $current = $this->program->currentPlanPayload($user);
        $configuration = $this->program->processingConfiguration($user);
        $violations = CreatorPolicyViolation::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'current_plan' => $current,
                'plans' => CreatorPlan::query()->active()->with('processingProfile')->orderBy('monthly_price_minor')->get()
                    ->map(fn (CreatorPlan $plan) => $this->program->planPayload($plan)),
                'processing' => [
                    'recommended_profile' => [
                        'id' => $configuration['profile']->id,
                        'name' => $configuration['profile']->name,
                        'slug' => $configuration['profile']->slug,
                        'maximum_resolution' => $configuration['maximum_resolution'],
                        'description' => 'Optimized for reliable playback and lower storage usage.',
                    ],
                    'priority' => $configuration['priority'],
                    'concurrent_limit' => $configuration['concurrent_limit'],
                    'retry_limit' => $configuration['retry_limit'],
                    'polling_interval_seconds' => (int) $this->program->setting('polling_interval_seconds', 15),
                    'addons' => CreatorProcessingAddon::query()->with('processingProfile')->orderBy('price_minor')->get()
                        ->map(function (CreatorProcessingAddon $addon) use ($current): array {
                            $requiresPro = (bool) data_get($addon->metadata, 'requires_creator_pro', false);
                            $eligible = ! $requiresPro || $current['slug'] === 'creator-pro';

                            return [
                                'id' => $addon->id,
                                'name' => $addon->name,
                                'slug' => $addon->slug,
                                'description' => $addon->description,
                                'price_minor' => $addon->price_minor,
                                'storage_multiplier' => (float) $addon->storage_multiplier,
                                'enabled' => $addon->is_enabled,
                                'eligible' => $eligible,
                                'processing_profile' => $addon->processingProfile ? [
                                    'name' => $addon->processingProfile->name,
                                    'slug' => $addon->processingProfile->slug,
                                    'maximum_resolution' => $addon->processingProfile->maximum_resolution,
                                    'hls_enabled' => $addon->processingProfile->hls_enabled,
                                ] : null,
                            ];
                        }),
                ],
                'assistance_services' => CreatorAssistanceService::query()->where('is_enabled', true)->orderBy('fee_minor')->get()
                    ->map(fn (CreatorAssistanceService $service) => [
                        'id' => $service->id,
                        'name' => $service->name,
                        'slug' => $service->slug,
                        'fee_minor' => $service->fee_minor,
                        'description' => $service->description,
                    ]),
                'price_limits' => $this->program->priceLimits(),
                'subscription_pool' => [
                    'creator_pool_bps' => $this->program->subscriptionPoolBps(),
                    'narabox_retained_bps' => max(0, 10_000 - $this->program->subscriptionPoolBps()),
                    'metric' => 'qualified_watch_time',
                ],
                'account_standing' => [
                    'status' => $violations->isEmpty() ? 'good_standing' : 'attention_required',
                    'strikes' => (int) $violations->sum('strikes'),
                    'publishing_enabled' => ! (bool) optional($user->creatorPermission)->is_suspended,
                    'withdrawals_enabled' => (bool) optional($user->creatorPermission)->withdrawals_enabled,
                    'suspension_ends_at' => $violations->pluck('suspension_ends_at')->filter()->max()?->toIso8601String(),
                    'reason' => $violations->first()?->reason,
                ],
            ],
        ]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->creatorAccessAllowed($user)) {
            return $this->notCreator();
        }

        $validated = $request->validate([
            'plan_id' => ['required', 'integer', Rule::exists('creator_plans', 'id')->where('is_active', true)],
            'auto_renew' => ['nullable', 'boolean'],
        ]);
        $plan = CreatorPlan::query()->findOrFail($validated['plan_id']);
        $subscription = $this->program->requestPlanChange($user, $plan, (bool) ($validated['auto_renew'] ?? false));

        return response()->json([
            'success' => true,
            'message' => $subscription->status === 'active'
                ? 'Your Creator Program plan is active.'
                : 'Your Creator Pro request is saved. Complete payment using the reference shown in your plan details; an administrator will activate it after confirmation.',
            'data' => [
                'subscription_id' => $subscription->id,
                'status' => $subscription->status,
                'payment_reference' => $subscription->payment_reference,
                'amount_due_minor' => $subscription->amount_paid_minor,
                'current_plan' => $this->program->currentPlanPayload($user),
            ],
        ], $subscription->status === 'pending' ? 202 : 200);
    }

    public function assistanceIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->creatorAccessAllowed($user)) {
            return $this->notCreator();
        }

        return response()->json([
            'success' => true,
            'data' => CreatorAssistanceRequest::query()
                ->where('user_id', $user->id)
                ->with(['service', 'processingAddon', 'vj'])
                ->latest()
                ->get()
                ->map(fn (CreatorAssistanceRequest $item) => $this->formatAssistance($item)),
        ]);
    }

    public function processingIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->creatorAccessAllowed($user)) {
            return $this->notCreator();
        }

        $jobs = CreatorContentSubmission::query()
            ->where('user_id', $user->id)
            ->with(['content', 'creatorProcessingProfile'])
            ->latest('updated_at')
            ->get()
            ->map(function (CreatorContentSubmission $job): array {
                $content = $job->content;
                $status = (string) $job->processing_status;
                $label = match ($status) {
                    'queued', 'not_started' => 'Waiting',
                    'uploading' => 'Uploading',
                    'processing' => 'Optimizing',
                    'ready' => 'Ready',
                    'processing_failed' => 'Failed',
                    default => str($status)->replace('_', ' ')->title()->toString(),
                };

                return [
                    'id' => (string) $job->id,
                    'title' => $content?->title ?? 'Untitled submission',
                    'content_type' => class_basename((string) $job->content_type),
                    'content_id' => $job->content_id,
                    'source' => $job->submission_source,
                    'processing_profile' => $job->creatorProcessingProfile?->name
                        ?? data_get($job->processing_profile, 'mode', '720 Compact'),
                    'processing_status' => $status,
                    'status_label' => $job->processing_stage ?: $label,
                    'progress_percent' => (int) ($job->progress_percent ?? 0),
                    'started_at' => $job->created_at?->toIso8601String(),
                    'finished_at' => $job->completed_at?->toIso8601String(),
                    'failure_reason' => $job->failure_reason,
                    'retryable' => (bool) data_get($job->result_metadata, 'retryable', true),
                ];
            });

        return response()->json(['success' => true, 'data' => $jobs]);
    }

    public function requestAssistance(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->creatorAccessAllowed($user)) {
            return $this->notCreator();
        }

        $validated = $request->validate([
            'creator_assistance_service_id' => ['required', 'integer', Rule::exists('creator_assistance_services', 'id')->where('is_enabled', true)],
            'content_type' => ['nullable', Rule::in(['movie', 'tv_show'])],
            'content_id' => ['nullable', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:255'],
            'year' => ['nullable', 'integer', 'between:1888,'.(now()->year + 2)],
            'telegram_url' => ['nullable', 'url', 'max:2048'],
            'video_url' => ['nullable', 'url', 'max:2048'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'vj_id' => ['nullable', 'integer', Rule::exists('vjs', 'id')],
            'creator_processing_addon_id' => ['nullable', 'integer', Rule::exists('creator_processing_addons', 'id')],
            'requested_monetization' => ['nullable', 'array'],
            'requested_monetization.subscription_enabled' => ['nullable', 'boolean'],
            'requested_monetization.rent_enabled' => ['nullable', 'boolean'],
            'requested_monetization.purchase_enabled' => ['nullable', 'boolean'],
            'requested_monetization.rent_price_minor' => ['nullable', 'integer', 'min:0'],
            'requested_monetization.purchase_price_minor' => ['nullable', 'integer', 'min:0'],
            'subscription_plan_ids' => ['nullable', 'array'],
            'subscription_plan_ids.*' => ['integer', Rule::exists('subscription_plans', 'id')],
        ]);

        if (blank($validated['telegram_url'] ?? null) && blank($validated['video_url'] ?? null)) {
            throw ValidationException::withMessages([
                'telegram_url' => ['Provide a Telegram URL or a direct video URL for the assistance request.'],
            ]);
        }

        $content = $this->ownedContent($user, $validated['content_type'] ?? null, $validated['content_id'] ?? null);
        $service = CreatorAssistanceService::query()->findOrFail($validated['creator_assistance_service_id']);
        $addon = ! empty($validated['creator_processing_addon_id'])
            ? CreatorProcessingAddon::query()->findOrFail($validated['creator_processing_addon_id'])
            : null;
        if ($addon && ! $addon->is_enabled) {
            throw ValidationException::withMessages(['creator_processing_addon_id' => ['This processing add-on is not currently available.']]);
        }

        $vjId = $validated['vj_id'] ?? $this->resolveVjProfile($user)?->id;
        if ($vjId && ! $user->isAdmin() && (int) $vjId !== (int) $this->resolveVjProfile($user)?->id) {
            throw ValidationException::withMessages(['vj_id' => ['Choose the VJ profile linked to your creator account.']]);
        }

        $limits = $this->program->priceLimits();
        $monetization = $validated['requested_monetization'] ?? [];
        $this->validateRequestedPrice($monetization, 'purchase', $limits['purchase']);
        $this->validateRequestedPrice($monetization, 'rent', $limits['rent']);

        $item = CreatorAssistanceRequest::create([
            'user_id' => $user->id,
            'creator_assistance_service_id' => $service->id,
            'content_type' => $content ? $content::class : null,
            'content_id' => $content?->id,
            'vj_id' => $vjId,
            'creator_processing_addon_id' => $addon?->id,
            'title' => $validated['title'],
            'year' => $validated['year'] ?? null,
            'telegram_url' => $validated['telegram_url'] ?? null,
            'video_url' => $validated['video_url'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'requested_monetization' => $monetization ?: null,
            'subscription_plan_ids' => $validated['subscription_plan_ids'] ?? [],
            'fee_minor' => (int) $service->fee_minor + (int) ($addon?->price_minor ?? 0),
            'status' => 'submitted',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Your managed assistance request has been sent to NaraBox.',
            'data' => $this->formatAssistance($item->load(['service', 'processingAddon', 'vj'])),
        ], 201);
    }

    private function ownedContent($user, ?string $type, ?int $id): Movie|TVShow|null
    {
        if (! $type || ! $id) {
            return null;
        }

        return $type === 'movie'
            ? $this->creatorMovieQuery($user)->findOrFail($id)
            : $this->creatorTvShowQuery($user)->findOrFail($id);
    }

    /** @param array<string, mixed> $monetization @param array{min_minor: int, max_minor: int} $limits */
    private function validateRequestedPrice(array $monetization, string $type, array $limits): void
    {
        $enabled = (bool) ($monetization["{$type}_enabled"] ?? false);
        if (! $enabled) {
            return;
        }
        $value = (int) ($monetization["{$type}_price_minor"] ?? 0);
        if ($value < $limits['min_minor'] || $value > $limits['max_minor']) {
            throw ValidationException::withMessages([
                "requested_monetization.{$type}_price_minor" => ["Price must be between {$limits['min_minor']} and {$limits['max_minor']} UGX."],
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function formatAssistance(CreatorAssistanceRequest $item): array
    {
        return [
            'id' => $item->id,
            'service' => $item->service?->name,
            'title' => $item->title,
            'year' => $item->year,
            'status' => $item->status,
            'fee_minor' => $item->fee_minor,
            'processing_addon' => $item->processingAddon?->name,
            'requested_at' => $item->created_at?->toIso8601String(),
            'reviewed_at' => $item->reviewed_at?->toIso8601String(),
            'admin_notes' => $item->admin_notes,
        ];
    }
}
