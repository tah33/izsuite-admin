<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\Audience;
use Illuminate\Foundation\Http\FormRequest;

/** An audience added, or renamed and described anew (Doc 21 Phase B2a). */
class SaveAudienceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'        => ['required', 'string', 'max:'.Audience::MAX_NAME],
            'description' => ['nullable', 'string', 'max:'.Audience::MAX_DESCRIPTION],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'   => 'Give the audience a name.',
            'name.max'        => 'An audience\'s name can be at most :max characters.',
            'description.max' => 'A description can be at most :max characters.',
        ];
    }
}
