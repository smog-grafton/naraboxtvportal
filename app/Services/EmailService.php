<?php

namespace App\Services;

use App\Mail\DynamicMail;
use App\Models\CommunicationLog;
use App\Models\EmailTemplate;
use App\Models\SmtpSetting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class EmailService
{
    public static function queue(string $to, string $templateName, array $data = []): bool
    {
        try {
            app(CommunicationService::class)->queueTemplatedEmail($to, $templateName, $data);

            return true;
        } catch (\Throwable $exception) {
            Log::error('Transactional email could not be queued', ['template' => $templateName, 'error' => $exception->getMessage()]);

            return false;
        }
    }

    /**
     * Send email using template
     */
    public static function send(string $to, string $templateName, array $data = []): bool
    {
        $log = null;

        try {
            // Get active SMTP settings
            $smtpSettings = SmtpSetting::getActive();

            if ($smtpSettings) {
                // Apply SMTP settings to config
                $smtpSettings->applyToConfig();
            } else {
                // Fallback to .env settings if no DB settings
                Log::warning('No active SMTP settings found, using .env configuration');
            }

            $log = CommunicationLog::create([
                'channel' => 'email',
                'recipient' => $to,
                'template_name' => $templateName,
                'status' => 'pending',
            ]);

            $template = EmailTemplate::getByName($templateName);
            if (! $template) {
                throw new \RuntimeException("Email template [{$templateName}] not found.");
            }

            $rendered = $template->render($data);
            $log->update([
                'subject' => $rendered['subject'],
            ]);

            // Security-sensitive messages (verification and password reset)
            // deliberately send in the request, rather than waiting for a worker.
            // They are still recorded in the same delivery ledger as queued mail.
            Mail::to($to)->send(new DynamicMail($templateName, $data));

            $log->update([
                'status' => 'sent',
                'sent_at' => now(),
                'provider_response' => ['mailer' => config('mail.default'), 'delivery' => 'synchronous'],
                'error_message' => null,
            ]);

            Log::info('Email sent successfully', [
                'to' => $to,
                'template' => $templateName,
            ]);

            return true;
        } catch (\Throwable $e) {
            $errorMessage = $e->getMessage();

            if ($log) {
                $log->update([
                    'status' => 'failed',
                    'failed_at' => now(),
                    'error_message' => mb_substr($errorMessage, 0, 65535),
                ]);
            }

            // Check for specific SMTP errors
            if (strpos($errorMessage, '554') !== false || strpos($errorMessage, 'Disabled by user') !== false) {
                Log::error('SMTP rejected the account. Check the active SMTP account in Hestia and the mail server logs.', [
                    'to' => $to,
                    'template' => $templateName,
                    'error' => $errorMessage,
                ]);
            } elseif (strpos($errorMessage, '535') !== false || strpos($errorMessage, 'authentication') !== false) {
                Log::error('SMTP Authentication Failed: Check username and password in SMTP settings.', [
                    'to' => $to,
                    'template' => $templateName,
                    'error' => $errorMessage,
                ]);
            } else {
                Log::error('Email sending failed: '.$errorMessage, [
                    'to' => $to,
                    'template' => $templateName,
                    'error' => $e->getTraceAsString(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            }

            return false;
        }
    }

    /**
     * Send verification code email
     */
    public static function sendVerificationCode(string $to, string $code): bool
    {
        return self::send($to, 'verification_code', ['code' => $code]);
    }

    /**
     * Send welcome email
     */
    public static function sendWelcome(string $to, string $name): bool
    {
        return self::send($to, 'welcome', ['name' => $name, 'user_name' => $name]);
    }

    /**
     * Send payment success email
     */
    public static function sendPaymentSuccess(string $to, array $paymentData): bool
    {
        if (isset($paymentData['name']) && ! isset($paymentData['user_name'])) {
            $paymentData['user_name'] = $paymentData['name'];
        }

        return self::send($to, 'payment_success', $paymentData);
    }
}
