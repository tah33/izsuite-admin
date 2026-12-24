<?php

namespace App\Http\Requests\Api\Documents;

use App\Enums\NumberingPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveNumberingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** No prefix is an empty one, never "unknown". Left out, numbers start again with the period they carry. */
    protected function prepareForValidation(): void
    {
        $this->merge(['prefix' => trim((string) $this->input('prefix', '')), 'restart' => $this->input('restart', $this->input('period'))]);
    }

    /**
     * How a kind of document is numbered (Doc 11 section 21), for a save and
     * for a preview of it alike. A prefix is up to 20 letters, digits and
     * # / . _ - and may be empty; a number starts at 1 or above and is padded
     * to 1 to 10 digits. Numbers start again only with a period they carry
     * (NumberingPeriod::restarts). Whether a number carries the location's
     * code may be left out - it stays as it was.
     */
    public function rules(): array
    {
        return [
            'prefix'          => ['string', 'max:20', 'regex:/^[\pL\pN#\/._-]*$/u'],
            'starting_number' => ['required', 'integer', 'min:1', 'max:999999999'],
            'number_length'   => ['required', 'integer', 'min:1', 'max:10'],
            'period'          => ['required', Rule::enum(NumberingPeriod::class)],
            'restart'         => ['required', Rule::in(array_column(NumberingPeriod::tryFrom((string) $this->input('period'))?->restarts() ?? NumberingPeriod::cases(), 'value'))],
            'location_code'   => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            'starting_number' => 'starting number',
            'number_length'   => 'number length',
        ];
    }

    public function messages(): array
    {
        return [
            'prefix.regex'        => 'A prefix uses letters, numbers and # / . _ - only, such as INV-.',
            'number_length.*'     => 'A number has 1 to 10 digits.',
            'starting_number.min' => 'Numbers start at 1 or above.',
            'period.*'            => 'Choose whether numbers carry a period.',
            'restart.*'           => $this->input('period') === NumberingPeriod::None->value
                ? 'Numbers without a period never start again: they would repeat earlier ones.'
                : 'Numbers start again with a period they carry, or never.',
        ];
    }
}
