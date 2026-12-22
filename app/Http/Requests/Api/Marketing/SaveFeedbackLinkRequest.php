<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\FeedbackLink;
use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase I2a: a feedback template's own link, in Settings - where it is put, what it asks with, whose location, on or off. */
class SaveFeedbackLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'        => ['required', 'string', 'max:'.FeedbackLink::MAX_NAME],
            'template_id' => ['required', 'integer'],
            'location_id' => ['nullable', 'integer'],
            'is_active'   => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'        => 'Say where the link goes, such as "At the counter".',
            'name.max'             => 'A link\'s name can be at most :max characters.',
            'template_id.required' => 'Choose the feedback template it asks with.',
        ];
    }
}
