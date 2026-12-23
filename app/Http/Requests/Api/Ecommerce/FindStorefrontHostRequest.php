<?php

namespace App\Http\Requests\Api\Ecommerce;

use Illuminate\Foundation\Http\FormRequest;

/** The name a request reached izSuite at (Doc 19 Phase A3), asked about by the server - or a store's code, for where that store is. */
class FindStorefrontHostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'domain' => ['required_without:store', 'string', 'max:253'],
            'store'  => ['required_without:domain', 'string', 'max:100'],
        ];
    }
}
