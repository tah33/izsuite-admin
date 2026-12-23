<?php

namespace App\Http\Requests\Api\Ecommerce;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A customer's review of a product (Doc 19 Phase I4a): its rating, 1 to 5,
 * an optional title, and their words - 10 to 2000 characters, against reviews
 * that say nothing and walls of text alike.
 */
class SubmitStoreReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'title'  => ['nullable', 'string', 'max:100'],
            'body'   => ['required', 'string', 'min:10', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'rating.required' => __('Choose a rating from 1 to 5 stars.'),
            'rating.integer'  => __('Choose a rating from 1 to 5 stars.'),
            'rating.min'      => __('Choose a rating from 1 to 5 stars.'),
            'rating.max'      => __('Choose a rating from 1 to 5 stars.'),
            'title.max'       => __('Keep the title to 100 characters.'),
            'body.required'   => __('Tell us what you think of it.'),
            'body.min'        => __('Tell us a little more: 10 characters at least.'),
            'body.max'        => __('Keep your review to 2000 characters.'),
        ];
    }
}
