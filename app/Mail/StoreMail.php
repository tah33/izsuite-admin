<?php

namespace App\Mail;

use App\Support\StoreLanguage;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;

/**
 * An e-mail from a store to its customer (Doc 19 section 19.35), in the
 * language it is sent in - Mail::to()->locale() - with the words a store has
 * for it (StoreLanguage), on the page emails.layouts.store makes.
 */
abstract class StoreMail extends Mailable
{
    /** What Laravel writes and sends an e-mail within. */
    public function withLocale($locale, $callback)
    {
        return StoreLanguage::speak($locale, $callback);
    }

    /** Its views, emails.$view and emails.$view-text, showing $with - and the side a line of theirs ends on: the left one in Arabic. */
    protected function written(string $view, array $with): Content
    {
        return new Content(
            view: "emails.{$view}",
            text: "emails.{$view}-text",
            with: [...$with, 'end' => StoreLanguage::isRightToLeft() ? 'left' : 'right'],
        );
    }
}
