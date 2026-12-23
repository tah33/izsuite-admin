<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Models\User\EcommerceReviewReport;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A customer's report on a review shown on a product's page (Doc 19 Phase
 * I4b): why it should not be there, and their comments - asked for with
 * Something else - up to 500 characters.
 */
class ReportStoreReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason'   => ['required', Rule::in(array_keys(EcommerceReviewReport::REASON_WORDS))],
            'comments' => ['nullable', 'string', 'max:500', 'required_if:reason,'.EcommerceReviewReport::OTHER],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required'      => __('Tell us what is wrong with it.'),
            'reason.in'            => __('Tell us what is wrong with it.'),
            'comments.required_if' => __('Tell us more in your comments.'),
            'comments.max'         => __('Keep your comments to 500 characters.'),
        ];
    }
}
