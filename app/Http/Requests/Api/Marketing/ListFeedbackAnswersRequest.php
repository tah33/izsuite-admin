<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\FeedbackAnswer;
use App\Models\User\FeedbackRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase I1a: the feedback given, a page of it or its scores: by template, what it is about, contact, mood, day, location and follow-up, and by its words. */
class ListFeedbackAnswersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search'      => ['nullable', 'string', 'max:100'],
            'template_id' => ['nullable', 'integer'],
            'about'       => ['nullable', Rule::in(array_keys(FeedbackRequest::ABOUT))],
            'contact_id'  => ['nullable', 'integer'],
            'source'      => ['nullable', Rule::in(FeedbackAnswer::SOURCES)],
            'mood'        => ['nullable', Rule::in(FeedbackAnswer::MOODS)],
            'follow_up'   => ['nullable', Rule::in(['waiting', 'done'])],
            'location_id' => ['nullable', 'integer'],
            'from'        => ['nullable', 'date_format:Y-m-d'],
            'to'          => ['nullable', 'date_format:Y-m-d', ...($this->filled('from') ? ['after_or_equal:from'] : [])],
            'page'        => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return ['to.after_or_equal' => 'The last day cannot be before the first.'];
    }
}
