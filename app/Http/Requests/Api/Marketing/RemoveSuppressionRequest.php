<?php

namespace App\Http\Requests\Api\Marketing;

use Illuminate\Foundation\Http\FormRequest;

/** Why an entry comes off the suppression list (Doc 21 section 21.7: "a valid reason"), kept with it. */
class RemoveSuppressionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Say why it comes off the list: the reason is kept with it.',
            'reason.min'      => 'Say why it comes off the list: the reason is kept with it.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['reason' => trim((string) $this->input('reason'))]);
    }
}
