<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A refund made to an online order's customer (Doc 19 sections 19.33 and
 * 19.35 - Phase I2a, "refund completed"): what was refunded, what went back
 * and how, and what is kept as their credit - from the platform's address
 * under the store's name, with replies to the store's support e-mail. Its
 * refund comes ready to show (StoreRefundMailer), and it is kept with the
 * order's other e-mails.
 *
 * Sent from SendStoreOrderEmail's queue job, so not queued itself.
 */
class StoreRefundMail extends Mailable
{
    public function __construct(
        public string $mailSubject,
        public string $storeName,
        public ?string $replyToAddress,
        public ?string $supportPhone,
        public array $refund,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->storeName),
            replyTo: $this->replyToAddress ? [new Address($this->replyToAddress, $this->storeName)] : [],
            subject: $this->mailSubject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.store-refund',
            text: 'emails.store-refund-text',
            with: ['storeName' => $this->storeName, 'supportPhone' => $this->supportPhone, 'refund' => $this->refund],
        );
    }
}
