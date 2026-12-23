<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Lang;
use Locale;

/**
 * The languages izSuite speaks to a store's customers in (Doc 19 section
 * 19.4). What it tells them - the API's messages, their e-mails - is written
 * in English in __(), and lang/store has it in the others; the words of the
 * store's pages are the frontend's, in the same languages. What the business
 * wrote itself stays as it wrote it.
 *
 * lang/store is read only once a store speaks: the dashboard stays in English
 * and the admin panel in the words of lang/ itself, whichever language is the
 * platform's default one.
 */
final class StoreLanguage
{
    public const ENGLISH = 'en';

    /** Each by its code, as the frontend's STORE_LANGUAGES lists them. */
    public const SPOKEN = [self::ENGLISH, 'es', 'fr', 'ar'];

    private const RIGHT_TO_LEFT = ['ar'];

    /** Seen by no one: what is beside it reads from left to right. */
    private const LEFT_TO_RIGHT_MARK = "\u{200E}";

    /** The one a store speaks now: none outside speak(). */
    private static ?string $speaking = null;

    /**
     * What $work gives, done in $language - English for none, or for one
     * izSuite has no words in: its messages, its dates' months and its
     * countries' names. Then the language before it is spoken again.
     */
    public static function speak(?string $language, Closure $work): mixed
    {
        [$locale, $speaking] = [app()->getLocale(), self::$speaking];

        self::readWords();
        self::$speaking = in_array($language, self::SPOKEN, true) ? $language : self::ENGLISH;
        app()->setLocale(self::$speaking);

        try {
            return $work();
        } finally {
            self::$speaking = $speaking;
            app()->setLocale($locale);
        }
    }

    /** The language spoken now: English outside a store. */
    public static function current(): string
    {
        return self::$speaking ?? self::ENGLISH;
    }

    public static function isRightToLeft(): bool
    {
        return in_array(self::current(), self::RIGHT_TO_LEFT, true);
    }

    /**
     * An amount, a phone number or a date in figures, for a sentence read
     * from right to left: its sign stays in front of it - "$13.00", where it
     * would be shown as "13.00$". Any other value as it is.
     */
    public static function inOrder(string $figures): string
    {
        return self::isRightToLeft() && preg_match('/^[\p{L}\x{200E}]|\p{Arabic}/u', $figures) === 0 ? self::LEFT_TO_RIGHT_MARK.$figures : $figures;
    }

    /**
     * What the business or its customer wrote, for a message read from right
     * to left: a line that starts in a script read from left to right keeps
     * its own order, with its full stop at its end.
     */
    public static function asWritten(string $words): string
    {
        return self::isRightToLeft()
            ? preg_replace('/^[^\p{L}\r\n]*+(?!\p{Arabic}|\p{Hebrew})\p{L}[^\r\n]*/mu', self::LEFT_TO_RIGHT_MARK.'$0'.self::LEFT_TO_RIGHT_MARK, $words) ?? $words
            : $words;
    }

    /** Country $code by its name in the language spoken now - in English, by izSuite's own name for it. */
    public static function country(?string $code): ?string
    {
        $name = $code === null || self::current() === self::ENGLISH ? '' : (string) Locale::getDisplayRegion("-{$code}", self::current());

        return in_array($name, ['', $code], true) ? Countries::name($code) : $name;
    }

    /** lang/store read after lang/ - so what both say is said as it says it. */
    private static function readWords(): void
    {
        if (! in_array(lang_path('store'), Lang::getLoader()->paths(), true)) {
            Lang::addPath(lang_path('store'));
            // What was read before it is read again.
            Lang::setLoaded([]);
        }
    }
}
