<?php

namespace Tests\Feature;

use App\Models\Partner;
use App\Models\User;
use App\Services\PartnerAttributionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class PartnerAttributionRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_anonymous_click_survives_ip_change_and_registration_retry(): void
    {
        $partner = $this->partner('ONE');
        $service = app(PartnerAttributionService::class);
        $visit = $service->recordVisit($this->request('10.0.0.1', 'NaraBox Browser'), $partner->slug);

        $user = User::factory()->create();
        $registration = $this->request('10.0.0.99', 'Different Browser', [
            'partner_click_id' => $visit->anonymous_click_id,
        ]);
        $attribution = $service->attributeFromRequest($user, $registration);

        $this->assertSame($partner->id, $attribution?->partner_id);
        $this->assertSame('explicit_link', $attribution?->attribution_method);
        $this->assertSame('attributed', $visit->fresh()->attribution_status);
        $this->assertNull(data_get($visit->metadata, 'ip'));
    }

    public function test_single_same_device_ip_candidate_can_recover_attribution(): void
    {
        $partner = $this->partner('TWO');
        $service = app(PartnerAttributionService::class);
        $service->recordVisit($this->request('10.0.0.2', 'NaraBox Android'), $partner->slug);
        $user = User::factory()->create();

        $attribution = $service->attributeFromRequest($user, $this->request('10.0.0.2', 'NaraBox Android'));

        $this->assertSame($partner->id, $attribution?->partner_id);
        $this->assertSame('ip_fallback', $attribution?->attribution_method);
    }

    public function test_unique_ip_candidate_can_recover_web_to_app_attribution(): void
    {
        $partner = $this->partner('CROSSDEVICE');
        $service = app(PartnerAttributionService::class);
        $service->recordVisit($this->request('10.0.0.22', 'Mobile Safari'), $partner->slug);
        $user = User::factory()->create();

        $attribution = $service->attributeFromRequest($user, $this->request('10.0.0.22', 'NaraBox Android App'));

        $this->assertSame($partner->id, $attribution?->partner_id);
        $this->assertSame('ip_fallback', $attribution?->attribution_method);
        $this->assertFalse((bool) data_get($attribution?->metadata, 'device_match'));
    }

    public function test_shared_ip_with_two_partners_is_never_auto_assigned(): void
    {
        $service = app(PartnerAttributionService::class);
        $service->recordVisit($this->request('10.0.0.3', 'Shared Device'), $this->partner('THREE')->slug);
        $service->recordVisit($this->request('10.0.0.3', 'Shared Device'), $this->partner('FOUR')->slug);

        $attribution = $service->attributeFromRequest(
            User::factory()->create(),
            $this->request('10.0.0.3', 'Shared Device')
        );

        $this->assertNull($attribution);
        $this->assertDatabaseCount('partner_attributions', 0);
        $this->assertDatabaseCount('partner_referral_events', 2);
        $this->assertSame(2, \App\Models\PartnerReferralEvent::query()->where('attribution_status', 'ambiguous')->count());
    }

    public function test_existing_account_login_recovers_a_unique_recent_partner_visit(): void
    {
        config(['api.enabled' => false, 'security.enabled' => false]);
        $partner = $this->partner('LOGIN');
        app(PartnerAttributionService::class)->recordVisit(
            $this->request('10.0.0.44', 'Mobile Safari'),
            $partner->slug
        );
        $user = User::factory()->create();

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.44'])
            ->withHeader('User-Agent', 'NaraBox Android App')
            ->postJson('/api/v1/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ])
            ->assertOk();

        $this->assertDatabaseHas('partner_attributions', [
            'user_id' => $user->id,
            'partner_id' => $partner->id,
            'attribution_method' => 'ip_fallback',
        ]);
    }

    private function partner(string $suffix): Partner
    {
        return Partner::query()->create([
            'user_id' => User::factory()->create()->id,
            'display_name' => 'Partner '.$suffix,
            'slug' => 'partner-'.strtolower($suffix),
            'referral_code' => 'PARTNER'.$suffix,
            'status' => 'active',
            'attribution_window_days' => 7,
            'commission_duration_days' => 180,
        ]);
    }

    private function request(string $ip, string $userAgent, array $input = []): Request
    {
        return Request::create('/register', 'POST', $input, [], [], [
            'REMOTE_ADDR' => $ip,
            'HTTP_USER_AGENT' => $userAgent,
        ]);
    }
}
