<?php

namespace App\Http\Requests\Frontend;

use App\Models\User\CustomerSubscriptionChange;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Doc 20 Phase H2a: a customer's answer to a new price, from their portal -
 * accepted or declined - with their name, as who answered. A refusal goes
 * back to the portal, said beside the answer.
 */
class AnswerPortalPriceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'answer' => ['required', Rule::in(CustomerSubscriptionChange::ANSWERS)],
            'name'   => ['required', 'string', 'max:100'],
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
            'answer.required' => 'Choose Accept or Decline.',
            'answer.in'       => 'Choose Accept or Decline.',
            'name.required'   => 'Please enter your name: who answers.',
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'your name'];
    }
}
