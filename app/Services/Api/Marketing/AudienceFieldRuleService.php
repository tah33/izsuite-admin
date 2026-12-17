<?php

namespace App\Services\Api\Marketing;

use App\Models\User\AudienceField;
use App\Models\User\Workspace;
use App\Repositories\User\AudienceFieldRepository;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

/**
 * A dynamic audience's rules on the Audience fields (Doc 21 section 21.8's
 * custom fields, Phase B3c): up to MAX conditions, each on one of the
 * business's fields - switched off too, as its values are kept - and each a
 * contact's value in it, by the field's type:
 *
 *  - text: values - equal to any, whatever their case;
 *  - choice: values - any of its options;
 *  - yes_no: value - yes or no;
 *  - number: min and/or max;
 *  - date: from and/or to.
 *
 * A sensitive personal characteristic is used only once the lawful basis for
 * using it is recorded (21.8). The conditions are checked here, as they hang
 * on each field's type, and kept tidy: see checked().
 */
class AudienceFieldRuleService
{
    public const MAX = 10;

    /** The most values a text condition has. */
    public const MAX_TEXT = 20;

    public function __construct(
        protected AudienceFieldRepository $fields,
    ) {}

    /**
     * $conditions - structurally validated, see SaveAudienceFiltersRequest -
     * as they are kept: in the order given, each with only its type's keys,
     * values once each and trimmed, numbers in one form. Each refused one's
     * error keyed under $prefix.audience_fields.{index}.
     *
     * @return list<array<string, mixed>>
     */
    public function checked(Workspace $workspace, array $conditions, string $prefix): array
    {
        $conditions = array_values($conditions);
        $fields     = $this->fields->ofIds($workspace, array_map(fn (array $condition) => (int) $condition['field_id'], $conditions))->keyBy('id');
        $kept       = [];
        $errors     = [];

        foreach ($conditions as $index => $condition) {
            $field = $fields->get((int) $condition['field_id']);
            $at    = "{$prefix}.audience_fields.{$index}";

            if ($field === null) {
                $errors["{$at}.field_id"] = 'Choose one of your audience fields.';
            } elseif ($field->is_sensitive && blank($field->lawful_basis)) {
                $errors["{$at}.field_id"] = "{$field->name} is sensitive: record the lawful basis for using it, in Settings → Marketing, first.";
            } else {
                [$rule, $key, $error] = $this->typed($field, $condition);
                $error === null ? $kept[] = ['field_id' => $field->id, ...$rule] : $errors["{$at}.{$key}"] = $error;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $kept;
    }

    /**
     * $condition's rule on $field - by its type - or the key and error that
     * refuse it.
     *
     * @return array{0: array<string, mixed>, 1: string, 2: string|null}
     */
    private function typed(AudienceField $field, array $condition): array
    {
        return match ($field->type) {
            'text'   => $this->texts($condition['values'] ?? []),
            'choice' => $this->choices($field, $condition['values'] ?? []),
            'yes_no' => in_array($condition['value'] ?? null, ['yes', 'no'], true)
                ? [['value' => $condition['value']], 'value', null]
                : [[], 'value', 'Choose yes or no.'],
            'number' => $this->range($condition, 'min', 'max', fn (string $value) => preg_match('/^-?\d{1,13}(\.\d{1,4})?$/', $value) === 1, ContactAudienceValueService::number(...), 'Give a number, with up to 4 decimals.', 'At most can\'t be below at least.'),
            'date'   => $this->range($condition, 'from', 'to', fn (string $value) => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $day) === 1 && checkdate((int) $day[2], (int) $day[3], (int) $day[1]), fn (string $value) => $value, 'Give a date.', 'To can\'t be before from.'),
            default  => [[], 'field_id', 'This field cannot be used in a rule.'],
        };
    }

    /** A text condition's values: trimmed, once whatever their case, as typed first. */
    private function texts(array $given): array
    {
        $values = [];
        foreach ($given as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                $values[mb_strtolower($value)] ??= $value;
            }
        }

        return match (true) {
            $values === []                   => [[], 'values', 'Give at least one value.'],
            count($values) > self::MAX_TEXT => [[], 'values', 'Give at most '.self::MAX_TEXT.' values.'],
            default                          => [['values' => array_values($values)], 'values', null],
        };
    }

    /** A choice condition's values: each one of its options, once, in the options' order. */
    private function choices(AudienceField $field, array $given): array
    {
        $given   = array_map(fn ($value) => trim((string) $value), $given);
        $options = $field->options ?? [];

        return match (true) {
            array_diff($given, $options) !== [] => [[], 'values', 'Choose from its options.'],
            $given === []                       => [[], 'values', 'Choose at least one option.'],
            default                             => [['values' => array_values(array_intersect($options, $given))], 'values', null],
        };
    }

    /**
     * A range's ends - $low and $high, either or both - each $valid, in the
     * form $tidy gives it, $low no higher than $high (compared as numbers or
     * as Y-m-d text).
     */
    private function range(array $condition, string $low, string $high, callable $valid, callable $tidy, string $invalid, string $reversed): array
    {
        $ends = [];
        foreach ([$low, $high] as $end) {
            $raw = $condition[$end] ?? null;
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                continue;
            }
            if (! is_scalar($raw) || is_bool($raw) || ! $valid($value = trim((string) $raw))) {
                return [[], $end, $invalid];
            }
            $ends[$end] = $tidy($value);
        }

        if ($ends === []) {
            return [[], $low, 'Give one end or both.'];
        }

        // Numbers compared exactly, as decimals; dates as their Y-m-d text.
        if (isset($ends[$low], $ends[$high]) && ($low === 'min' ? BigDecimal::of($ends[$high])->isLessThan($ends[$low]) : $ends[$high] < $ends[$low])) {
            return [[], $high, $reversed];
        }

        return [$ends, $low, null];
    }
}
