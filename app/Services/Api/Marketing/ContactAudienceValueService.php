<?php

namespace App\Services\Api\Marketing;

use App\Models\User\AudienceField;
use App\Models\User\Contact;
use App\Models\User\ContactAudienceValue;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\AudienceFieldRepository;
use App\Repositories\User\ContactRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A contact's values in the business's Audience fields (Doc 21 Phase B3b),
 * on their page: seen with View Marketing, changed under Manage Audiences
 * while Marketing is on - each value checked as its field's type - and the
 * change logged on the contact, a sensitive field's values left out of the
 * log. A field switched off is no longer asked; its values are kept.
 */
class ContactAudienceValueService
{
    use RefusesConflicts;

    public function __construct(
        protected AudienceFieldRepository $fields,
        protected ContactRepository $contacts,
    ) {}

    /**
     * The fields still asked, in their order, each with contact $contactId's
     * value as the API gives it: text and a choice's option as typed, a
     * number as a string, a date as Y-m-d, yes or no as true or false.
     *
     * @return Collection<int, AudienceField>
     */
    public function ofContact(Workspace $workspace, int $contactId): Collection
    {
        $contact = $this->contact($workspace, $contactId);
        $values  = $this->fields->valuesOf($workspace, $contact->id);

        return $this->fields->active($workspace)->toBase()->map(fn (AudienceField $field) => $field->setAttribute('value', $this->shown($field, $values->get($field->id))));
    }

    /**
     * Contact $contactId's values made $values - by field id, null or empty
     * to clear one - by $user: each field one still asked, each value its
     * type's. The fields after.
     *
     * @param  array<int|string, mixed>  $values
     * @return Collection<int, AudienceField>
     */
    public function setForContact(Workspace $workspace, User $user, int $contactId, array $values): Collection
    {
        $contact = $this->contact($workspace, $contactId);

        if ($contact->isMerged()) {
            $this->refuse('This contact was merged into another: change that one\'s fields.');
        }

        $fields  = $this->fields->active($workspace)->keyBy('id');
        $current = $this->fields->valuesOf($workspace, $contact->id);
        $writes  = [];
        $errors  = [];

        foreach ($values as $id => $raw) {
            $field = $fields->get((int) $id);

            if ($field === null) {
                $errors["values.{$id}"] = 'Choose one of your audience fields.';
            } elseif ($raw === null || (is_string($raw) && trim($raw) === '')) {
                $writes[$field->id] = null;
            } else {
                [$columns, $error] = $this->typed($field, $raw, $current->get($field->id));
                $error === null ? $writes[$field->id] = $columns : $errors["values.{$field->id}"] = $error;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($user, $contact, $fields, $current, $writes) {
            $changes = [];

            foreach ($writes as $id => $columns) {
                $field  = $fields->get($id);
                $before = $this->shown($field, $current->get($id));
                $after  = $columns === null ? null : $this->present($field, $columns);

                if ($before === $after) {
                    continue;
                }

                $columns === null ? $this->fields->clearValue($contact->id, $id) : $this->fields->saveValue($contact->id, $id, $columns, $user->id);
                $changes[$field->name] = $field->is_sensitive ? null : ['setting' => $field->name, 'from' => $this->logged($before), 'to' => $this->logged($after)];
            }

            // Each field changed named; a sensitive one's values left out of the log.
            if ($changes !== []) {
                ActivityLogService::record('updated', "Changed {$contact->name}'s audience fields: ".implode(', ', array_keys($changes)), $contact, ['source' => 'api', 'changes' => array_values(array_filter($changes))]);
            } else {
                ActivityLogService::skipForThisRequest();
            }
        });

        return $this->ofContact($workspace, $contact->id);
    }

    /**
     * $raw as $field keeps it - its columns - with the error that refuses it,
     * if any. A choice keeps a value its field no longer offers.
     *
     * @return array{0: array<string, string>|null, 1: string|null}
     */
    private function typed(AudienceField $field, mixed $raw, ?ContactAudienceValue $had): array
    {
        $text = is_scalar($raw) && ! is_bool($raw) ? trim((string) $raw) : null;

        return match ($field->type) {
            'text'   => $text !== null && mb_strlen($text) <= AudienceField::TEXT_LENGTH
                ? [['value_text' => $text], null]
                : [null, 'Keep it to '.AudienceField::TEXT_LENGTH.' characters.'],
            'number' => $text !== null && preg_match('/^-?\d{1,13}(\.\d{1,4})?$/', $text)
                ? [['value_number' => $text], null]
                : [null, 'Enter a number, with up to 4 decimals.'],
            'date'   => $text !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $day) && checkdate((int) $day[2], (int) $day[3], (int) $day[1])
                ? [['value_date' => $text], null]
                : [null, 'Enter a date.'],
            'choice' => $text !== null && (in_array($text, $field->options ?? [], true) || $text === $had?->value_text)
                ? [['value_text' => $text], null]
                : [null, 'Choose one of its options.'],
            'yes_no' => in_array($raw, [true, false, 1, 0, '1', '0'], true)
                ? [['value_text' => (bool) $raw ? 'yes' : 'no'], null]
                : [null, 'Answer yes or no.'],
            default  => [null, 'This field cannot be filled in.'],
        };
    }

    /** A stored value as the API gives it - null for none. */
    private function shown(AudienceField $field, ?ContactAudienceValue $value): string|bool|null
    {
        return $value === null ? null : $this->present($field, [
            'value_text'   => $value->value_text,
            'value_number' => $value->value_number,
            'value_date'   => $value->value_date?->toDateString(),
        ]);
    }

    /** A value as the activity log shows it: yes or no as words. */
    private function logged(string|bool|null $value): ?string
    {
        return is_bool($value) ? ($value ? 'Yes' : 'No') : $value;
    }

    /** $columns as the API gives them. */
    private function present(AudienceField $field, array $columns): string|bool|null
    {
        return match ($field->type) {
            'number' => isset($columns['value_number']) ? self::number((string) $columns['value_number']) : null,
            'date'   => $columns['value_date'] ?? null,
            'yes_no' => isset($columns['value_text']) ? $columns['value_text'] === 'yes' : null,
            default  => $columns['value_text'] ?? null,
        };
    }

    /**
     * A number as typed ("012.50") or as stored ("12.5000") in one form,
     * without its leading or trailing zeros and never -0 ("12.5") - kept
     * as text, so no digit is lost to a float.
     */
    public static function number(string $value): string
    {
        $negative = str_starts_with($value, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($value, '+-'), 2), 2, '');
        $whole    = ltrim($whole, '0') ?: '0';
        $fraction = rtrim($fraction, '0');
        $number   = $fraction === '' ? $whole : "{$whole}.{$fraction}";

        return $negative && $number !== '0' ? "-{$number}" : $number;
    }

    private function contact(Workspace $workspace, int $id): Contact
    {
        return $this->contacts->findFor($workspace, $id) ?? abort(404, 'Contact not found.');
    }
}
