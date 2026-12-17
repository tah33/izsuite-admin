<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\AudienceField;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A contact's values in the business's Audience fields (Doc 21 Phase B3b), by
 * field id: null or empty clears one, a field left out stays as it is. Each
 * value is checked as its field's type (see ContactAudienceValueService).
 */
class SaveContactAudienceValuesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'values' => ['present', 'array', 'max:'.AudienceField::MAX_FIELDS],
        ];
    }

    public function messages(): array
    {
        return [
            'values.present' => 'Give the values, by field.',
            'values.array'   => 'Give the values, by field.',
        ];
    }
}
