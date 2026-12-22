<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\User\FeedbackRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Doc 21 Phase I1a: a page of the requests for feedback, by status, template, what they are about or contact, and by name. */
class ListFeedbackRequestsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search'      => ['nullable', 'string', 'max:100'],
            'status'      => ['nullable', Rule::in(FeedbackRequest::STATUSES)],
            'template_id' => ['nullable', 'integer'],
            'about'       => ['nullable', Rule::in(array_keys(FeedbackRequest::ABOUT))],
            'contact_id'  => ['nullable', 'integer'],
            'page'        => ['nullable', 'integer', 'min:1'],
        ];
    }
}
