<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\FeedbackAnswer;
use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase I1a: feedback marked as followed up, with a note of what was done - or not, to be looked at again. */
class FollowUpFeedbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'done' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:'.FeedbackAnswer::MAX_NOTE],
        ];
    }

    public function messages(): array
    {
        return ['note.max' => 'A note can be at most :max characters.'];
    }
}
