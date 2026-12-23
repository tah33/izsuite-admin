<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * A sentence of an e-mail to a store's customer, said once for both of its
 * views: what stands out in it - an order's number, an amount - is marked by
 * bold(), and a code or a phone number, which reads from left to right in
 * Arabic too, by code(). html() shows them so, and text() as they are. What
 * the business or the customer wrote goes through own().
 */
final class EmailSentence
{
    /** Private-use characters, which nothing said has. */
    private const TAGS = [
        "\u{E000}" => '<strong>',
        "\u{E001}" => '</strong>',
        "\u{E002}" => '<span dir="ltr">',
        "\u{E003}" => '</span>',
        "\u{E004}" => '<strong style="white-space:nowrap;">',
    ];

    /** Read from right to left, a number such as "INV-00003" stays on one line: its halves would swap sides. */
    public static function bold(?string $words): string
    {
        return (StoreLanguage::isRightToLeft() && ! str_contains((string) $words, ' ') ? "\u{E004}" : "\u{E000}")."{$words}\u{E001}";
    }

    public static function code(?string $code): string
    {
        return StoreLanguage::isRightToLeft() ? "\u{E002}{$code}\u{E003}" : (string) $code;
    }

    /** What the business or the customer wrote, in its own order (StoreLanguage::asWritten) - null where they wrote nothing. */
    public static function own(?string $words): ?string
    {
        return $words === null ? null : StoreLanguage::asWritten($words);
    }

    /** $said as HTML, a new line where it has one. */
    public static function html(?string $said): HtmlString
    {
        return new HtmlString(strtr(nl2br(e($said), false), self::TAGS));
    }

    public static function text(?string $said): string
    {
        $said = preg_replace_callback('/\x{E002}([^\x{E003}]*)\x{E003}/u', fn (array $code) => StoreLanguage::inOrder($code[1]), (string) $said) ?? (string) $said;

        return str_replace(array_keys(self::TAGS), '', $said);
    }

    /** A line of a text view: $value under its $name, "Total: $21.00" - "Total : $21.00" in French. */
    public static function named(string $name, string $value): string
    {
        return __(':name: :value', ['name' => $name, 'value' => StoreLanguage::inOrder($value)]);
    }
}
