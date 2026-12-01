<?php

namespace App\Support;

/**
 * What holds a product review for moderation even while Settings → eCommerce
 * publishes reviews at once (Doc 19 section 19.34 - Phase I4a): a link in its
 * title or words, or one of the business's own held words - each a word or a
 * few, separated by commas, found whole and whatever their capitals.
 */
final class ReviewHeldWords
{
    /** The words as Settings keeps them: each trimmed and small, once, apart by ", " - none as null. */
    public static function normalise(?string $words): ?string
    {
        $list = self::listOf($words);

        return $list === [] ? null : implode(', ', $list);
    }

    /** Whether $text has a link in it: a web address (http:// or https://) or one starting www. */
    public static function hasLink(string $text): bool
    {
        return preg_match('~(?:\bhttps?://|\bwww\.)~iu', $text) === 1;
    }

    /** Whether $text has one of $words in it, whole: "ass" holds back "an ass", never "a class". */
    public static function found(string $text, ?string $words): bool
    {
        foreach (self::listOf($words) as $word) {
            if (preg_match('~(?<![\p{L}\p{N}])'.preg_quote($word, '~').'(?![\p{L}\p{N}])~iu', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function listOf(?string $words): array
    {
        $list = array_map(fn (string $word) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $word) ?? '')), preg_split('/[,\n]/u', (string) $words) ?: []);

        return array_values(array_unique(array_filter($list, fn (string $word) => $word !== '')));
    }
}
