<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Models\User\EcommerceReturn;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A customer's request to return some of an order's products (Doc 19 Phase
 * I1a): each product by its order line, with how many; why; what they would
 * like done; and their comments - asked for when the reason is Other. What
 * is left of each to return is StorefrontReturns' to check.
 */
class SubmitStoreReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'lines'            => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.line'     => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'reason'           => ['required', Rule::in(EcommerceReturn::REASONS)],
            'resolution'       => ['required', Rule::in(EcommerceReturn::RESOLUTIONS)],
            'comments'         => ['nullable', 'string', 'max:'.EcommerceReturn::MAX_TEXT, 'required_if:reason,other'],
        ];
    }

    public function messages(): array
    {
        return [
            'lines.required'            => __('Choose what you would like to return.'),
            'lines.min'                 => __('Choose what you would like to return.'),
            'lines.*.quantity.required' => __('Say how many.'),
            'lines.*.quantity.integer'  => __('Return whole items.'),
            'lines.*.quantity.min'      => __('Return one at least.'),
            'reason.required'           => __('Tell us why you are returning it.'),
            'reason.in'                 => __('Tell us why you are returning it.'),
            'resolution.required'       => __('Choose what you would like us to do.'),
            'resolution.in'             => __('Choose what you would like us to do.'),
            'comments.required_if'      => __('Tell us more in your comments.'),
            'comments.max'              => __('Keep your comments to 2000 characters.'),
        ];
    }
}
