<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class SmtpSetting extends Model
{
    protected $fillable = [
        'mailer',
        'host',
        'port',
        'username',
        'password',
        'encryption',
        'smtp_verify_peer',
        'from_address',
        'from_name',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'port' => 'integer',
        'smtp_verify_peer' => 'boolean',
    ];

    protected $hidden = [
        'password',
    ];

    public function setPasswordAttribute($value)
    {
        $this->attributes['password'] = Crypt::encryptString($value);
    }

    public function getPasswordAttribute($value)
    {
        try {
            return Crypt::decryptString($value);
        } catch (\Exception $e) {
            return $value;
        }
    }

    public static function getActive(): ?self
    {
        return self::where('is_active', true)->first();
    }

    public function applyToConfig(): void
    {
        // Laravel 12 passes the remaining SMTP config values to Symfony's DSN
        // as options. Symfony Mailer 7.4 uses verify_peer to configure the
        // SSL stream context for both implicit TLS and STARTTLS.
        config([
            'mail.default' => $this->mailer,
            'mail.mailers.smtp.host' => $this->host,
            'mail.mailers.smtp.port' => $this->port,
            'mail.mailers.smtp.username' => $this->username,
            'mail.mailers.smtp.password' => $this->password,
            'mail.mailers.smtp.encryption' => $this->encryption,
            'mail.mailers.smtp.scheme' => strtolower((string) $this->encryption) === 'ssl' ? 'smtps' : 'smtp',
            'mail.mailers.smtp.require_tls' => in_array(strtolower((string) $this->encryption), ['ssl', 'tls'], true),
            'mail.mailers.smtp.verify_peer' => $this->smtp_verify_peer ?? true,
            'mail.from.address' => $this->from_address,
            'mail.from.name' => $this->from_name ?? config('app.name'),
        ]);

        // MailManager caches transports. Purge the configured mailer so a
        // changed certificate policy is used by this request/worker cycle.
        if (app()->bound('mail.manager')) {
            $mailManager = app('mail.manager');

            if (method_exists($mailManager, 'purge')) {
                $mailManager->purge($this->mailer);
            }
        }
    }
}
