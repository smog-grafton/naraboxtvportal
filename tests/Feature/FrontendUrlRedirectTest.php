<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AuthController;
use App\Models\User;
use App\Services\AccountSecurityService;
use App\Services\AuthSessionService;
use App\Services\FrontendUrlService;
use App\Services\PartnerAttributionService;
use App\Services\RegistrationSecurityService;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class FrontendUrlRedirectTest extends TestCase
{
    public function test_google_oauth_success_redirect_starts_at_the_configured_frontend_callback(): void
    {
        config([
            'app.env' => 'production',
            'app.frontend_url' => 'https://naraboxtv.com',
        ]);

        $user = Mockery::mock(User::class)->makePartial();
        $user->setAttribute('id', 42);
        $user->setAttribute('name', 'Test User');
        $user->setAttribute('email', 'test@example.com');
        $user->shouldReceive('createToken')
            ->once()
            ->with('web_google')
            ->andReturn((object) ['plainTextToken' => 'test-token']);

        $controller = Mockery::mock(AuthController::class, [
            app(AuthSessionService::class),
            app(RegistrationSecurityService::class),
            app(AccountSecurityService::class),
            app(FrontendUrlService::class),
        ])->makePartial();
        $controller->shouldAllowMockingProtectedMethods()
            ->shouldReceive('findOrCreateUserFromGoogleUser')
            ->once()
            ->andReturn([$user, false]);

        $attribution = Mockery::mock(PartnerAttributionService::class);
        $attribution->shouldReceive('attributeFromRequest')->once();
        $this->app->instance(PartnerAttributionService::class, $attribution);

        $provider = Mockery::mock();
        $provider->shouldReceive('stateless')->once()->andReturnSelf();
        $provider->shouldReceive('user')->once()->andReturn((object) []);
        Socialite::shouldReceive('driver')->once()->with('google')->andReturn($provider);

        $response = $controller->handleGoogleCallback(Request::create('/api/v1/auth/google/callback'));

        $this->assertStringStartsWith(
            'https://naraboxtv.com/auth/callback?',
            $response->headers->get('Location')
        );
    }

    public function test_google_oauth_error_redirect_uses_the_configured_frontend(): void
    {
        config([
            'app.env' => 'production',
            'app.frontend_url' => 'https://naraboxtv.com',
        ]);

        $provider = Mockery::mock();
        $provider->shouldReceive('stateless')->once()->andReturnSelf();
        $provider->shouldReceive('user')->once()->andThrow(new RuntimeException('provider failure'));
        Socialite::shouldReceive('driver')->once()->with('google')->andReturn($provider);

        $response = app(AuthController::class)->handleGoogleCallback(Request::create('/api/v1/auth/google/callback'));

        $this->assertSame(
            'https://naraboxtv.com/auth/callback?error=authentication_failed',
            $response->headers->get('Location')
        );
    }

    public function test_google_oauth_error_cannot_redirect_to_localhost_when_frontend_configuration_is_missing(): void
    {
        config([
            'app.env' => 'production',
            'app.frontend_url' => null,
        ]);

        $provider = Mockery::mock();
        $provider->shouldReceive('stateless')->once()->andReturnSelf();
        $provider->shouldReceive('user')->once()->andThrow(new RuntimeException('provider failure'));
        Socialite::shouldReceive('driver')->once()->with('google')->andReturn($provider);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('FRONTEND_URL is required');
        app(AuthController::class)->handleGoogleCallback(Request::create('/api/v1/auth/google/callback'));
    }
}
