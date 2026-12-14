<?php

namespace App\Http\Requests\Frontend;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Doc 20 Phase H2a: a customer confirming their subscription's next term
 * from their portal, with their name, as who confirmed it. A refusal goes
 * back to the portal, said beside it.
 */
class RenewFromPortalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
        ];
    }

    /** Back to the portal, at the subscription answered - whatever page sent it. */
    protected function getRedirectUrl(): string
    {
        return route('portal.show', $this->route('token')).'#subscription-'.$this->route('id');
    }

    public function messages(): array
    {
        return ['name.required' => 'Please enter your name: who confirms it.'];
    }

    public function attributes(): array
    {
        return ['name' => 'your name'];
    }
}
