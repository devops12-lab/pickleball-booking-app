<?php

namespace App\Mail;

use App\Services\Mail\ResilientFailoverTransport;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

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
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function headers(): Headers
    {
        if ($this->correlationId === null || trim($this->correlationId) === '') {
            return new Headers;
        }

        return new Headers(
            text: [
                ResilientFailoverTransport::CORRELATION_HEADER => trim($this->correlationId),
            ],
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mail.transactional');
    }
}
