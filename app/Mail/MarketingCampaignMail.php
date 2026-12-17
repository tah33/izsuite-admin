<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * Doc 21 Phase C3a: a campaign's e-mail to one recipient - or a test of it -
 * as MarketingEmailRenderer makes it, from izSuite's address under the
 * sender's name, replies going to the sender's reply-to address. Its
 * unsubscribe link goes in the headers too, for mail programs' one-click
 * unsubscribe (RFC 8058); a test's, which unsubscribes no one, does not.
 */
class MarketingCampaignMail extends Mailable
{
    public function __construct(
        public string $mailSubject,
        public string $htmlBody,
        public string $senderName,
        public ?string $replyToAddress,
        public ?string $unsubscribe = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->senderName),
            replyTo: $this->replyToAddress ? [new Address($this->replyToAddress, $this->senderName)] : [],
            subject: $this->mailSubject,
        );
    }

    public function content(): Content
    {
        return new Content(htmlString: $this->htmlBody);
    }

    public function headers(): Headers
    {
        return new Headers(text: $this->unsubscribe ? [
            'List-Unsubscribe'      => '<'.$this->unsubscribe.'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ] : []);
    }
}
