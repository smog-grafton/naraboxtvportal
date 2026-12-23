<?php

namespace Tests\Feature;

use App\Mail\RenderedTemplateMail;
use App\Jobs\SendTemplatedEmailJob;
use App\Services\CommunicationService;
use App\Models\EmailTemplate;
use App\Models\PasswordReset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PasswordRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_password_sends_a_reset_link_and_the_token_resets_the_password_once(): void
    {
        Mail::fake();
        Queue::fake();

        $user = User::factory()->create([
            'email' => 'recover@example.test',
            'password' => 'old-password',
        ]);

        EmailTemplate::create([
            'name' => 'password_reset',
            'subject' => 'Reset your password',
            'body' => '<a href="{{reset_url}}">Reset</a>',
            'variables' => ['email' => 'Recipient email', 'reset_url' => 'Reset URL'],
            'is_active' => true,
        ]);

        $this->withHeader('X-API-KEY', (string) config('api.key'))
            ->postJson('/api/v1/auth/forgot-password', [
                'email' => '  RECOVER@EXAMPLE.TEST ',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'If an account exists with this email, a password reset link has been sent.');

        $reset = PasswordReset::query()->where('email', $user->email)->firstOrFail();

        Queue::assertPushed(SendTemplatedEmailJob::class, function (SendTemplatedEmailJob $job): bool {
            return $job->templateName === 'password_reset' && $job->queue === 'communications';
        });
        Mail::assertNothingSent();
        $job = Queue::pushed(SendTemplatedEmailJob::class)->first();
        $job->handle(app(CommunicationService::class));
        Mail::assertSent(RenderedTemplateMail::class, fn ($mail) => str_contains($mail->render(), '/reset-password?'));
        $this->assertDatabaseHas('communication_logs', [
            'recipient' => $user->email,
            'template_name' => 'password_reset',
            'status' => 'sent',
        ]);

        $this->withHeader('X-API-KEY', (string) config('api.key'))
            ->postJson('/api/v1/auth/reset-password', [
                'email' => 'RECOVER@EXAMPLE.TEST',
                'token' => $reset->token,
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])->assertOk();

        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
        $this->assertTrue($reset->refresh()->used);

        $this->withHeader('X-API-KEY', (string) config('api.key'))
            ->postJson('/api/v1/auth/reset-password', [
                'email' => $user->email,
                'token' => $reset->token,
                'password' => 'another-password',
                'password_confirmation' => 'another-password',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'Invalid or expired reset token');
    }
}
