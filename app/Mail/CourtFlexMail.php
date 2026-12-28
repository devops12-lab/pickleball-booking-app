<?php

namespace App\Mail;

use App\Services\Mail\ResilientFailoverTransport;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

/**
 * Every CourtFlex email: one layout, with an HTML and a plain-text version.
 * Emails sent because of a person's notification settings carry a one-click
 * unsubscribe link for that kind of email.
 */
class CourtFlexMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  list<string>  $lines
     */
    public function __construct(
        public readonly string $subjectLine,
        public readonly array $lines,
        public readonly ?string $actionUrl = null,
        public readonly ?string $actionLabel = null,
        public readonly ?string $correlationId = null,
        public readonly ?string $unsubscribeUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function headers(): Headers
    {
        $text = [];

        if ($this->correlationId !== null && trim($this->correlationId) !== '') {
            $text[ResilientFailoverTransport::CORRELATION_HEADER] = trim($this->correlationId);
        }

        // Mail apps show their own unsubscribe button for these (RFC 8058).
        if ($this->unsubscribeUrl !== null) {
            $text['List-Unsubscribe'] = '<'.$this->unsubscribeUrl.'>';
            $text['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
        }

        return new Headers(text: $text);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.transactional',
            text: 'mail.transactional-text',
            with: [
                'websiteUrl' => self::frontend('/'),
                'privacyUrl' => self::frontend('/privacy-policy'),
                'termsUrl' => self::frontend('/terms-and-conditions'),
                'supportEmail' => (string) config('mail.from.address'),
            ],
        );
    }

    private static function frontend(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }
}
