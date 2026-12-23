<?php

namespace Tests\Unit;

use App\Services\FrontendUrlService;
use RuntimeException;
use Tests\TestCase;

class FrontendUrlServiceTest extends TestCase
{
    private FrontendUrlService $urls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->urls = app(FrontendUrlService::class);
    }

    public function test_production_builds_oauth_and_payment_urls_from_the_configured_frontend(): void
    {
        config([
            'app.env' => 'production',
            'app.frontend_url' => 'https://naraboxtv.com/',
        ]);

        $this->assertStringStartsWith(
            'https://naraboxtv.com/auth/callback',
            $this->urls->url('/auth/callback', ['token' => 'test-token'])
        );
        $this->assertSame(
            'https://naraboxtv.com/payment/callback?tx_ref=NBX-123',
            $this->urls->url('/payment/callback', ['tx_ref' => 'NBX-123'])
        );
    }

    public function test_production_missing_frontend_url_fails_instead_of_falling_back_to_localhost(): void
    {
        config(['app.env' => 'production', 'app.frontend_url' => null]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('FRONTEND_URL is required');
        $this->urls->url('/auth/callback');
    }

    public function test_production_rejects_loopback_frontend_urls(): void
    {
        config([
            'app.env' => 'production',
            'app.frontend_url' => 'https://localhost:3000',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('localhost or loopback');
        $this->urls->baseUrl();
    }

    public function test_local_development_can_explicitly_use_localhost(): void
    {
        config([
            'app.env' => 'local',
            'app.frontend_url' => 'http://localhost:3000/',
        ]);

        $this->assertSame('http://localhost:3000', $this->urls->baseUrl());
        $this->assertSame(
            'http://localhost:3000/reset-password?token=abc&email=user%40example.com',
            $this->urls->url('/reset-password', ['token' => 'abc', 'email' => 'user@example.com'])
        );
    }

    public function test_production_requires_https_even_for_a_public_host(): void
    {
        config([
            'app.env' => 'production',
            'app.frontend_url' => 'http://naraboxtv.com',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTPS in production');
        $this->urls->baseUrl();
    }
}
