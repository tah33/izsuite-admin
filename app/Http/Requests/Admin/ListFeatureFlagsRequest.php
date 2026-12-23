<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Admin > Feature Flags' filters (Doc 15 section 15.12): a word in a feature's name, key or app, and whether it has a flag. */
class ListFeatureFlagsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'flag'   => ['nullable', Rule::in(['with', 'without'])],
        ];
    }
}
