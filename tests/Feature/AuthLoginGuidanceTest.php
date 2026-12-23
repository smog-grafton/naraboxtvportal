<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\TestCase;

class AuthLoginGuidanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['api.enabled' => false, 'security.enabled' => false]);
    }

    public function test_login_tells_a_new_customer_to_register(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'email' => 'new@example.test',
            'password' => 'not-a-real-password',
        ])->assertNotFound()
            ->assertJsonPath('code', 'ACCOUNT_NOT_FOUND')
            ->assertJsonPath('message', 'No NaraBox account matches that email address or phone number. Create an account to get started.');
    }

    public function test_wrong_password_on_a_google_linked_account_is_never_a_provider_lock(): void
    {
        $user = User::factory()->create(['password' => Hash::make('chosen-password'), 'password_set_at' => now()]);
        $this->linkGoogle($user, 'google-user-1');

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'not-the-password',
        ])->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_PASSWORD')
            ->assertJsonPath('alternative_providers', ['google'])
            ->assertJsonPath('password_set', true)
            ->assertJsonPath('message', 'That password is not correct. Try again, continue with Google, or reset your password.');
    }

    public function test_google_started_account_is_shown_how_to_add_a_password(): void
    {
        $user = User::factory()->create(['password' => Hash::make('generated-secret'), 'password_set_at' => null]);
        $this->linkGoogle($user, 'google-user-2');

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'a-guess',
        ])->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_PASSWORD')
            ->assertJsonPath('password_set', false)
            ->assertJsonPath('message', "That password doesn't match. You can continue with Google, or use “Forgot password?” to set a password for this account.");
    }

    public function test_register_with_an_existing_google_email_points_back_in(): void
    {
        $user = User::factory()->create(['email' => 'viewer@example.test', 'password_set_at' => null]);
        $this->linkGoogle($user, 'google-user-3');

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Viewer',
            'email' => 'Viewer@Example.test',
            'password' => 'chosen-password',
            'password_confirmation' => 'chosen-password',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'ACCOUNT_EXISTS')
            ->assertJsonPath('alternative_providers', ['google']);

        // The password was not attached without proof of ownership.
        $this->assertFalse(Hash::check('chosen-password', $user->fresh()->password));
    }

    public function test_password_account_can_add_google_and_keep_using_its_password(): void
    {
        $role = Role::query()->firstOrCreate(['name' => 'customer'], ['display_name' => 'Customer']);
        $user = User::factory()->create([
            'email' => 'both-ways@example.test',
            'password' => Hash::make('chosen-password'),
            'password_set_at' => now(),
            'role_id' => $role->id,
        ]);

        $googleUser = Mockery::mock(SocialiteUser::class);
        $googleUser->shouldReceive('getEmail')->andReturn('Both-Ways@example.test');
        $googleUser->shouldReceive('getId')->andReturn('google-both-ways');
        $googleUser->shouldReceive('getName')->andReturn('Both Ways');
        $googleUser->shouldReceive('getAvatar')->andReturn(null);
        $provider = Mockery::mock();
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('userFromToken')->with('google-token')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $this->postJson('/api/v1/auth/google/mobile', ['access_token' => 'google-token'])
            ->assertOk()
            ->assertJsonPath('data.is_new_user', false)
            ->assertJsonPath('data.user.id', $user->id);

        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'both-ways@example.test',
            'password' => 'chosen-password',
        ])->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.auth_methods', ['email', 'google', 'password']);
    }

    private function linkGoogle(User $user, string $googleId): void
    {
        SocialAccount::query()->create([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_user_id' => $googleId,
            'email' => $user->email,
        ]);
    }

    public function test_password_mismatch_has_a_recovery_message(): void
    {
        $user = User::factory()->create(['password' => Hash::make('correct-password')]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_PASSWORD')
            ->assertJsonPath('message', 'That password is not correct. Try again or reset your password.');
    }

    public function test_linked_google_account_can_also_use_a_valid_password(): void
    {
        $user = User::factory()->create(['password' => Hash::make('chosen-password')]);
        SocialAccount::query()->create([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_user_id' => 'google-user-with-password',
            'email' => $user->email,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'identifier' => $user->email,
            'password' => 'chosen-password',
        ])->assertOk()
            ->assertJsonPath('data.user.auth_methods', ['email', 'google', 'password']);
    }

    public function test_phone_password_login_accepts_common_uganda_formats(): void
    {
        $user = User::factory()->create([
            'phone' => '256700123456',
            'password' => Hash::make('chosen-password'),
        ]);

        foreach (['+256 700 123 456', '256700123456', '0700 123 456', '700123456'] as $phone) {
            $this->postJson('/api/v1/auth/login', [
                'identifier' => $phone,
                'password' => 'chosen-password',
            ])->assertOk()->assertJsonPath('data.user.phone', '256700123456');
        }
    }
}
