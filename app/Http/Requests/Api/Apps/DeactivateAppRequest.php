<?php

namespace App\Http\Requests\Api\Apps;

use Illuminate\Foundation\Http\FormRequest;

/** Turning an app off - with the apps that need it, when asked (Doc 13 section 10), and Loyalty's active coupons disabled with it, when asked (Doc 21 Phase J5a). */
class DeactivateAppRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'with_dependents' => ['sometimes', 'boolean'],
            'disable_coupons' => ['sometimes', 'boolean'],
        ];
    }
}
