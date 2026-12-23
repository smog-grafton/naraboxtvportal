<?php

namespace App\Mail;

use App\Models\EmailTemplate;
use App\Services\FrontendUrlService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PasswordResetMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $token;

    public string $email;

    /**
     * Create a new message instance.
     */
    public function __construct(string $email, string $token)
    {
        $this->email = $email;
        $this->token = $token;
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        $template = EmailTemplate::getByName('password_reset');
        $resetUrl = app(FrontendUrlService::class)->url('/reset-password', [
            'token' => $this->token,
            'email' => $this->email,
        ]);

        if ($template) {
            $rendered = $template->render([
                'email' => $this->email,
                'token' => $this->token,
                'reset_url' => $resetUrl,
            ]);

            return new Envelope(subject: $rendered['subject']);
        }

        return new Envelope(
            subject: 'NaraBox - Reset Your Password',
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        $template = EmailTemplate::getByName('password_reset');
        $resetUrl = app(FrontendUrlService::class)->url('/reset-password', [
            'token' => $this->token,
            'email' => $this->email,
        ]);

        if ($template) {
            $rendered = $template->render([
                'email' => $this->email,
                'token' => $this->token,
                'reset_url' => $resetUrl,
            ]);

            return new Content(htmlString: $rendered['body']);
        }

        // Fallback template
        $body = view('emails.password-reset', [
            'email' => $this->email,
            'token' => $this->token,
            'resetUrl' => $resetUrl,
        ])->render();

        return new Content(htmlString: $body);
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
