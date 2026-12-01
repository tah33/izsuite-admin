<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Models\User\EcommerceOrderEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Settings → eCommerce's customer e-mails (Doc 19 Phase I5): each kind once, whether it is sent, and the business's own words in it. */
class SaveEcommerceCustomerEmailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'emails'         => ['required', 'array', 'min:1', 'max:'.count(EcommerceOrderEmail::KINDS)],
            'emails.*.kind'  => ['required', 'distinct', Rule::in(EcommerceOrderEmail::KINDS)],
            'emails.*.send'  => ['required', 'boolean'],
            'emails.*.words' => ['nullable', 'string', 'max:'.EcommerceOrderEmail::MAX_WORDS],
        ];
    }

    public function messages(): array
    {
        return [
            'emails.*.words.max' => 'Keep your words to '.EcommerceOrderEmail::MAX_WORDS.' characters.',
        ];
    }
}
