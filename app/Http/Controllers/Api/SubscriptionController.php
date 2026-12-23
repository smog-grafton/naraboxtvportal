<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use Illuminate\Http\Request;

/**
 * @group Subscription plans
 *
 * Public list of subscription plans (no auth required).
 */
class SubscriptionController extends Controller
{
    /**
     * Filament stores features as [{"feature":"..."}]; mobile/web expect string[].
     *
     * @param  mixed  $features
     * @return list<string>
     */
    private function normalizeFeatures(mixed $features): array
    {
        if (! is_array($features)) {
            return [];
        }

        $out = [];
        foreach ($features as $item) {
            if (is_string($item)) {
                $out[] = $item;

                continue;
            }
            if (! is_array($item)) {
                continue;
            }
            if (isset($item['feature'])) {
                $out[] = (string) $item['feature'];

                continue;
            }
            if (isset($item['name'])) {
                $out[] = (string) $item['name'];

                continue;
            }
            if (isset($item['title'])) {
                $out[] = (string) $item['title'];
            }
        }

        return $out;
    }

    private function planFeatures(SubscriptionPlan $plan): array
    {
        $features = $this->normalizeFeatures($plan->features ?? []);
        $settings = app(\App\Services\DeviceSettings::class)->all();
        if ($settings['pairing_enabled'] && $plan->device_pairing_enabled) $features[] = 'Pair TVs and phones';
        if ($plan->max_linked_devices !== null) $features[] = $plan->max_linked_devices.' linked devices';
        if ($plan->max_concurrent_streams !== null) $features[] = $plan->max_concurrent_streams.' simultaneous streams';
        if ($settings['sharing_enabled'] && $plan->subscription_sharing_enabled && $plan->max_shared_members > 0) $features[] = 'Share subscription with '.$plan->max_shared_members.' other accounts';
        return array_values(array_unique($features));
    }

    /**
     * Get all active subscription plans
     */
    public function plans()
    {
        $plans = SubscriptionPlan::where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(function ($plan) {
                return [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'slug' => $plan->slug,
                    'description' => $plan->description,
                    'image_url' => $plan->artwork_path ? app(\App\Services\Storage\LaravelAssetUrlResolver::class)->publicUrl($plan->artwork_path) : null,
                    'duration_days' => $plan->duration_days,
                    'price' => $plan->price,
                    'currency' => 'UGX',
                    'device_pairing_enabled' => $plan->device_pairing_enabled,
                    'max_linked_devices' => $plan->max_linked_devices,
                    'max_concurrent_streams' => $plan->max_concurrent_streams,
                    'subscription_sharing_enabled' => $plan->subscription_sharing_enabled,
                    'max_shared_members' => $plan->max_shared_members,
                    'features' => $this->planFeatures($plan),
                ];
            });

        return response()->json($plans);
    }

    /**
     * Get a specific subscription plan
     */
    public function show($id)
    {
        $plan = SubscriptionPlan::findOrFail($id);

        return response()->json([
            'id' => $plan->id,
            'name' => $plan->name,
            'slug' => $plan->slug,
            'description' => $plan->description,
            'image_url' => $plan->artwork_path ? app(\App\Services\Storage\LaravelAssetUrlResolver::class)->publicUrl($plan->artwork_path) : null,
            'duration_days' => $plan->duration_days,
            'price' => $plan->price,
            'currency' => 'UGX',
                    'device_pairing_enabled' => $plan->device_pairing_enabled,
                    'max_linked_devices' => $plan->max_linked_devices,
                    'max_concurrent_streams' => $plan->max_concurrent_streams,
                    'subscription_sharing_enabled' => $plan->subscription_sharing_enabled,
                    'max_shared_members' => $plan->max_shared_members,
            'features' => $this->planFeatures($plan),
        ]);
    }
}
