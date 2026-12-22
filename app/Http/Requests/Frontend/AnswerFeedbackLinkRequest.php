<?php

namespace App\Http\Requests\Frontend;

use Closure;

/**
 * Doc 21 Phase I2a: feedback from the page of a template's own link - its
 * questions as a request's page takes them, and who is giving it if they
 * say: a name, and an e-mail address or a phone number to reach them by.
 */
class AnswerFeedbackLinkRequest extends AnswerFeedbackRequest
{
    public function rules(): array
    {
        $scores = array_diff_key(parent::rules(), array_flip(['may_contact', 'anonymous']));

        return [
            ...$scores,
            'name'    => ['nullable', 'string', 'max:150'],
            'contact' => ['nullable', 'string', 'max:255', function (string $attribute, mixed $value, Closure $fail) {
                if (! filter_var($value, FILTER_VALIDATE_EMAIL) && ! preg_match('/^\+?[0-9][0-9 ()\-.]{4,30}$/', (string) $value)) {
                    $fail('Enter an e-mail address or a phone number, or leave it empty.');
                }
            }],
            // Not shown to people: see FeedbackLinkPages.
            'website' => ['nullable', 'string'],
        ];
    }

    /** Back to the page - whatever page sent it. */
    protected function getRedirectUrl(): string
    {
        return route('feedback.link.show', $this->route('code'));
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'name.max'    => 'A name can be at most :max characters.',
            'contact.max' => 'That can be at most :max characters.',
        ];
    }
}
