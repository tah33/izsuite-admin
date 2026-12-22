<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\FeedbackTemplate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Doc 21 Phase I1a: a feedback template added or changed - at least one of its questions feedback by itself. */
class SaveFeedbackTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'            => ['required', 'string', 'max:'.FeedbackTemplate::MAX_NAME],
            'subject'         => ['required', 'string', 'max:'.FeedbackTemplate::MAX_SUBJECT, 'not_regex:/[\r\n]/'],
            'message'         => ['required', 'string', 'max:'.FeedbackTemplate::MAX_MESSAGE],
            'questions'       => ['required', 'array', 'min:1'],
            'questions.*'     => ['string', 'distinct', Rule::in(array_keys(FeedbackTemplate::QUESTIONS))],
            'allow_anonymous' => ['required', 'boolean'],
            'purpose_id'      => ['required', 'integer'],
            'agreed_only'     => ['required', 'boolean'],
            'valid_days'      => ['required', 'integer', 'min:1', 'max:'.FeedbackTemplate::MAX_DAYS],
            'thanks'          => ['nullable', 'string', 'max:'.FeedbackTemplate::MAX_THANKS],
            'is_active'       => ['required', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            $questions = $this->input('questions');

            if (is_array($questions) && $questions !== [] && ! $validator->errors()->has('questions') && array_intersect(FeedbackTemplate::ANSWERS, $questions) === []) {
                $validator->errors()->add('questions', 'Ask for a rating, satisfaction, how likely they are to recommend you or a comment too.');
            }
        }];
    }

    public function messages(): array
    {
        return [
            'name.required'       => 'Give the template a name.',
            'name.max'            => 'A template\'s name can be at most :max characters.',
            'subject.required'    => 'Enter the e-mail\'s subject.',
            'subject.max'         => 'The subject can be at most :max characters.',
            'subject.not_regex'   => 'The subject is one line.',
            'message.required'    => 'Write the e-mail\'s message.',
            'message.max'         => 'The message can be at most :max characters.',
            'questions.required'  => 'Choose at least one question.',
            'questions.min'       => 'Choose at least one question.',
            'questions.*.in'      => 'Choose among the questions offered.',
            'purpose_id.required' => 'Choose the consent purpose it keeps to.',
            'valid_days.required' => 'Enter how many days its link works.',
            'valid_days.integer'  => 'Enter whole days.',
            'valid_days.min'      => 'Its link works for at least a day.',
            'valid_days.max'      => 'Its link works for up to :max days.',
            'thanks.max'          => 'The thank-you can be at most :max characters.',
        ];
    }
}
