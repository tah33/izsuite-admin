<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\AudienceField;
use Illuminate\Foundation\Http\FormRequest;

/** Settings' Audience fields in a new order (Doc 21 Phase B3b): every one of the business's, once each. */
class ReorderAudienceFieldsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'ids'   => ['required', 'array', 'max:'.AudienceField::MAX_FIELDS],
            'ids.*' => ['integer', 'distinct'],
        ];
    }
}
