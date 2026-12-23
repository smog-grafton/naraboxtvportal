<?php

namespace Tests\Unit;

use App\Models\SmtpSetting;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\TestCase;

class SmtpSettingTest extends TestCase
{
    public function test_certificate_verification_defaults_to_enabled_in_runtime_config(): void
    {
        $setting = $this->makeSetting();

        $setting->applyToConfig();

        $this->assertTrue(config('mail.mailers.smtp.verify_peer'));
        $this->assertSame('smtp', config('mail.mailers.smtp.scheme'));
    }

    public function test_disabling_certificate_verification_relaxes_tls_validation_without_disabling_starttls(): void
    {
        $setting = $this->makeSetting(['smtp_verify_peer' => false]);

        $setting->applyToConfig();

        $transport = app('mail.manager')->mailer('smtp')->getSymfonyTransport();

        $this->assertInstanceOf(EsmtpTransport::class, $transport);
        $this->assertFalse($transport->getStream()->isTLS());
        $this->assertTrue($transport->isTlsRequired());
        $this->assertSame([
            'verify_peer' => false,
            'verify_peer_name' => false,
        ], $transport->getStream()->getStreamOptions()['ssl']);
    }

    private function makeSetting(array $overrides = []): SmtpSetting
    {
        return new SmtpSetting(array_merge([
            'mailer' => 'smtp',
            'host' => 'mail.example.test',
            'port' => 587,
            'username' => 'noreply@example.test',
            'password' => 'secret',
            'encryption' => 'tls',
            'smtp_verify_peer' => true,
            'from_address' => 'noreply@example.test',
            'from_name' => 'Narabox TV',
        ], $overrides));
    }
}
