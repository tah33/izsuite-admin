<?php

namespace App\Services\Api\Transfer;

use App\Models\User\Workspace;
use DateTimeImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Reading the cells of an import the way people fill in spreadsheets: words
 * in any case ("physical product", "Yes"), amounts with thousands separators
 * or a currency sign, and an empty cell for "nothing" - and checking the
 * result with the same form the app uses. Days and (Doc 21 Phase B4a)
 * birthdays are read as people write them too.
 */
trait ReadsCells
{
    /** Days as a file may write them, besides the business's own way - for day(). */
    protected const DAYS = ['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'd M Y', 'j M Y', 'd F Y', 'j F Y', 'Y/m/d'];

    /** What a Birthday column may hold - for birthday(). */
    protected const BIRTHDAY_HINT = 'A day and month, such as "14 March" - with the year, if known: "14 March 1990". Only an individual has one.';

    private const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];
    /** Yes and no, by the usual words - for choice(). */
    protected const YES_NO = ['yes' => ['y', 'true', '1', 'on'], 'no' => ['n', 'false', '0', 'off']];

    /** The cell of $key, trimmed; null when it is empty or the column was not matched. */
    protected function text(array $cells, string $key): ?string
    {
        $value = trim((string) ($cells[$key] ?? ''));

        return $value === '' ? null : $value;
    }

    /**
     * Which of $options a cell names - each option's key with the words that
     * mean it. Null for an empty cell, false for one that names none.
     *
     * @param  array<string, list<string>>  $options
     */
    protected function choice(?string $value, array $options): string|false|null
    {
        if ($value === null) {
            return null;
        }

        $said = $this->plain($value);

        foreach ($options as $key => $words) {
            foreach ([$key, ...$words] as $word) {
                if ($this->plain($word) === $said) {
                    return $key;
                }
            }
        }

        return false;
    }

    /**
     * An amount as the API takes it ("1234.50"): a currency sign or code and
     * spaces dropped, "1,234.50" read with its thousands separator, and
     * "12,50" with a decimal comma. Anything else is passed on as it is, for
     * the form's check to name.
     */
    protected function amount(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $number = (string) preg_replace('/^[^\d\-.,]+|[^\d.,]+$/u', '', str_replace(' ', '', $value));

        return match (true) {
            (bool) preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $number) => str_replace(',', '', $number),
            (bool) preg_match('/^\d+,\d{1,2}$/', $number)              => str_replace(',', '.', $number),
            $number === ''                                             => $value,
            default                                                    => $number,
        };
    }

    /** Folded for comparing: lower case, without spaces, dashes, underscores or dots. */
    protected function plain(string $value): string
    {
        return (string) preg_replace('/[\s\-_.\/&]+/u', '', mb_strtolower(trim($value)));
    }

    /**
     * What $request's rules - the app's own form - say about $payload, the
     * first message of each field, keyed by field: "tags.2" counts as "tags".
     *
     * @param  class-string<FormRequest>  $request
     */
    protected function formErrors(string $request, array $payload, array $attributes = []): array
    {
        $form = $request::create('/', 'POST', $payload);

        foreach ($attributes as $key => $value) {
            $form->attributes->set($key, $value);
        }

        $errors = [];

        foreach (Validator::make($payload, $form->rules(), $form->messages(), $form->attributes())->errors()->messages() as $key => $messages) {
            $errors[Str::before($key, '.')] ??= $messages[0];
        }

        return $errors;
    }

    /**
     * $typed as a day ("2026-12-31"): written so, as the business writes one,
     * or another usual way - its day and month with or without a nought
     * ("1/2/2027"). None: it is not one, nor a day that is (31/02/2027).
     */
    protected function day(Workspace $workspace, string $typed): ?string
    {
        foreach (array_unique(['Y-m-d', $workspace->date_format ?: 'd M Y', ...self::DAYS]) as $format) {
            foreach (array_unique([$format, strtr($format, ['d' => 'j', 'm' => 'n'])]) as $written) {
                $day = DateTimeImmutable::createFromFormat('!'.$written, $typed);

                if ($day !== false && strcasecmp($day->format($written), $typed) === 0) {
                    return $day->format('Y-m-d');
                }
            }
        }

        return null;
    }

    /**
     * Doc 21 Phase B4a: a birthday as a cell writes it - "14 March", "March
     * 14", "14 March 1990", "1990-03-14", or its day and month in figures,
     * in the order the business writes a day ("14/03", "14/03/1990") - as
     * its day, month and year (null when not given). Null for an empty
     * cell; for one that is no birthday, what is wrong.
     *
     * @return array{0: int, 1: int, 2: ?int}|string|null
     */
    protected function birthday(Workspace $workspace, ?string $value): array|string|null
    {
        if ($value === null) {
            return null;
        }

        $typed = mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($value)));
        $day   = '(\d{1,2})(?:st|nd|rd|th)?';
        $month = '([a-z]+)\.?';
        $year  = '(?:,?\s*(\d{4}))?';
        $found = match (true) {
            (bool) preg_match("/^{$day}\s+{$month}{$year}$/", $typed, $m)                         => [$m[1], $this->monthNamed($m[2]), $m[3] ?? ''],
            (bool) preg_match("/^{$month}\s+{$day}{$year}$/", $typed, $m)                         => [$m[2], $this->monthNamed($m[1]), $m[3] ?? ''],
            (bool) preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $typed, $m)                        => [$m[3], $m[2], $m[1]],
            (bool) preg_match('/^--(\d{2})-?(\d{2})$/', $typed, $m)                                 => [$m[2], $m[1], ''],
            (bool) preg_match('/^(\d{1,2})[\/.\-](\d{1,2})(?:[\/.\-](\d{4}))?$/', $typed, $m)        => str_starts_with(strtolower((string) $workspace->date_format), 'm')
                ? [$m[2], $m[1], $m[3] ?? '']
                : [$m[1], $m[2], $m[3] ?? ''],
            default                                                                                  => null,
        };

        if ($found === null || $found[1] === null || (int) $found[1] < 1 || (int) $found[1] > 12) {
            return 'Write a day and month, such as "14 March" - with the year, if known.';
        }

        [$day, $month, $year] = [(int) $found[0], (int) $found[1], $found[2] === '' ? null : (int) $found[2]];

        return match (true) {
            ! checkdate($month, $day, $year ?? 2000)                                        => 'There is no such day in that month.',
            $year !== null && $year < 1900                                                   => 'Write a year from 1900.',
            $year !== null && sprintf('%04d-%02d-%02d', $year, $month, $day) > now()->toDateString() => 'A birthday cannot be in the future.',
            default                                                                          => [$day, $month, $year],
        };
    }

    /** Doc 21 Phase B4a: a birthday as a CSV writes it - "14 March", "14 March 1990". */
    protected function birthdayWords(?int $day, ?int $month, ?int $year): ?string
    {
        return $day && $month ? trim("{$day} ".ucfirst(self::MONTHS[$month - 1]).' '.($year ?? '')) : null;
    }

    /** The form's word on a birthday's day, month or year, as the Birthday column's. */
    protected function birthdayErrors(array $errors): array
    {
        foreach (['birthday_day', 'birthday_month', 'birth_year'] as $key) {
            if (isset($errors[$key])) {
                $errors['birthday'] ??= $errors[$key];
                unset($errors[$key]);
            }
        }

        return $errors;
    }

    /** A month by its name, or its first three letters or more ("Sept") - null for none. */
    private function monthNamed(string $name): ?int
    {
        foreach (self::MONTHS as $index => $month) {
            if ($name === $month || (strlen($name) >= 3 && str_starts_with($month, $name))) {
                return $index + 1;
            }
        }

        return null;
    }
}
