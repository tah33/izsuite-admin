<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The e-mail asking a customer to confirm they want a business's marketing
 * by e-mail (Doc 21 Phase A2c): under Marketing's sender name, replies to
 * its reply-to address, with the link to confirm - $ask holds the name
 * they gave and that link. Not marketing itself: it has no unsubscribe
 * link, and ignored, nothing more comes.
 */
class MarketingOptInConfirmationMail extends Mailable
{
    public function __construct(
        public string $senderName,
        public ?string $replyToAddress,
        public array $ask,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->senderName),
            replyTo: $this->replyToAddress ? [new Address($this->replyToAddress, $this->senderName)] : [],
            subject: "Confirm you want e-mails from {$this->senderName}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.marketing-opt-in-confirmation',
            text: 'emails.marketing-opt-in-confirmation-text',
            with: ['senderName' => $this->senderName, 'ask' => $this->ask],
        );
    }
}
