<?php

namespace App\Http\Requests\Frontend;

use App\Models\User\FeedbackAnswer;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Doc 21 Phase I1a: a customer's feedback, from the page its link opens -
 * each question may be left out, but not all of them (FeedbackPages, which
 * knows what the template asks). A refusal goes back to the page.
 */
class AnswerFeedbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** A line's end as one character, as the page counts it. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('comment'))) {
            $this->merge(['comment' => str_replace("\r\n", "\n", $this->input('comment'))]);
        }
    }

    public function rules(): array
    {
        return [
            'rating'      => ['nullable', 'integer', 'min:1', 'max:'.FeedbackAnswer::TOP['rating']],
            'csat'        => ['nullable', 'integer', 'min:1', 'max:'.FeedbackAnswer::TOP['csat']],
            'nps'         => ['nullable', 'integer', 'min:0', 'max:'.FeedbackAnswer::TOP['nps']],
            'comment'     => ['nullable', 'string', 'max:'.FeedbackAnswer::MAX_COMMENT],
            'may_contact' => ['nullable', 'boolean'],
            'anonymous'   => ['nullable', 'boolean'],
        ];
    }

    /** Back to the page - whatever page sent it. */
    protected function getRedirectUrl(): string
    {
        return route('feedback.show', $this->route('token'));
    }

    public function messages(): array
    {
        return [
            'comment.max' => 'A comment can be at most :max characters.',
            'rating.*'    => 'Choose from 1 to 5 stars.',
            'csat.*'      => 'Choose how satisfied you were.',
            'nps.*'       => 'Choose from 0 to 10.',
        ];
    }
}
