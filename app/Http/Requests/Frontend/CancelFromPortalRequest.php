<?php

namespace App\Http\Requests\Frontend;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Doc 20 Phase H2b: a customer cancelling their subscription from their
 * portal - with their name, as who cancels it, why where they will say, and
 * a tick that they mean it. A refusal goes back to the portal, said beside it.
 */
class CancelFromPortalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'      => ['required', 'string', 'max:100'],
            // With how it came - " - through the customer portal, by {name}" - within the 500 its reason keeps.
            'reason'    => ['nullable', 'string', 'max:300'],
            'confirmed' => ['accepted'],
        ];
    }

    /** Back to the portal, at the subscription answered - whatever page sent it. */
    protected function getRedirectUrl(): string
    {
        return route('portal.show', $this->route('token')).'#subscription-'.$this->route('id');
    }

    public function messages(): array
    {
        return [
            'name.required'      => 'Please enter your name: who cancels it.',
            'confirmed.accepted' => 'Tick that you want it cancelled.',
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'your name', 'reason' => 'why'];
    }
}
