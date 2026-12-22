<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\FeedbackRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase I1a: a contact asked for feedback, with a template, about one of their records - or the business in general, with none. */
class AskForFeedbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'template_id'  => ['required', 'integer'],
            'contact_id'   => ['required', 'integer'],
            'about'        => ['required', Rule::in(array_keys(FeedbackRequest::ABOUT))],
            'subject_type' => ['nullable', 'string', Rule::in(array_merge(...array_values(FeedbackRequest::SUBJECTS)))],
            'subject_id'   => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'template_id.required' => 'Choose a feedback template.',
            'contact_id.required'  => 'Choose who to ask.',
            'about.required'       => 'Choose what it is about.',
            'about.in'             => 'Choose what it is about.',
        ];
    }
}
