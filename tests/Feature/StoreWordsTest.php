<?php

namespace Tests\Feature;

use App\Support\StoreLanguage;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Translation\MessageSelector;
use Tests\Concerns\FindsStoreWords;
use Tests\TestCase;

/**
 * What a store says in the languages it speaks besides English (Doc 19
 * section 19.4: lang/store): each text of its API and its e-mails, and
 * Laravel's own on what its customers typed, whole in every one of them.
 */
class StoreWordsTest extends TestCase
{
    use FindsStoreWords;

    /** Laravel's own, after a validation message that is one of several. */
    private const LARAVELS = ['(and :count more error)', '(and :count more errors)'];

    public function test_every_text_a_store_says_is_in_each_of_its_languages(): void
    {
        $said = [...array_keys($this->storeWords()), ...self::LARAVELS];

        foreach ($this->languages() as $language) {
            $words = File::json(lang_path("store/{$language}.json"));

            $this->assertSame([], array_values(array_diff($said, array_keys($words))), "Not in {$language}.");
            $this->assertSame([], array_values(array_diff(array_keys($words), $said)), "In {$language}, but said nowhere.");

            foreach ($words as $text => $translated) {
                $forms = explode('|', $translated);

                // A text that counts has a form for each of the language's plurals.
                if (str_contains($text, '|') || count($forms) > 1) {
                    $this->assertCount($this->plurals($language), $forms, "{$language}: {$text}");
                }

                foreach ($forms as $form) {
                    // How many there are may be a word of its own: "once", "a day".
                    $this->assertEqualsCanonicalizing(array_diff($this->valuesOf($text), ['count']), array_diff($this->valuesOf($form), ['count']), "{$language}: {$text}");
                    $this->assertNotSame('', trim($form), "{$language}: {$text}");
                }
            }
        }
    }

    public function test_every_validation_message_is_in_each_of_its_languages(): void
    {
        $laravels = Arr::except(require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php'), ['custom', 'attributes']);
        $fields   = null;

        foreach ($this->languages() as $language) {
            $messages = require lang_path("store/{$language}/validation.php");
            $named    = array_keys($messages['attributes']);
            $fields ??= $named;

            $this->assertSame($fields, $named, "The fields named in {$language}.");
            $this->assertEqualsCanonicalizing(array_keys(Arr::dot($laravels)), array_keys(Arr::dot(Arr::except($messages, 'attributes'))), "The messages in {$language}.");

            foreach (Arr::dot($laravels) as $key => $message) {
                $this->assertSame($this->valuesOf($message), $this->valuesOf(Arr::get($messages, $key)), "{$language}: {$key}");
            }
        }
    }

    /** @return list<string> */
    private function languages(): array
    {
        return array_values(array_diff(StoreLanguage::SPOKEN, [StoreLanguage::ENGLISH]));
    }

    private function plurals(string $language): int
    {
        return 1 + max(array_map(fn (int $count) => (new MessageSelector)->getPluralIndex($language, $count), range(0, 200)));
    }

    /** The names of the values $text says: ":name", ":Name" the same. */
    private function valuesOf(string $text): array
    {
        preg_match_all('/:([a-z_]+)/i', $text, $found);

        return collect($found[1])->map(strtolower(...))->unique()->sort()->values()->all();
    }
}
