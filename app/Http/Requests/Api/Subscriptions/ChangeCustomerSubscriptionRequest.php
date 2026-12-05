<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\CustomerSubscriptionChange;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A subscription's quantities and add-ons changed (Doc 20 Phase D2b), or
 * what that would come to: each line whose quantity changes, by its place
 * in its plan version; each of the version's add-ons taken or not, with its
 * quantity where it needs one - those not sent stay as they are; when -
 * today or at its next renewal - and why.
 */
class ChangeCustomerSubscriptionRequest extends FormRequest
{
    private const QUANTITY = ['numeric', 'decimal:0,3', 'gt:0', 'max:999999999.999'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'lines'                  => ['sometimes', 'array', 'max:50'],
            'lines.*.plan_position'  => ['required', 'integer', 'min:0'],
            'lines.*.quantity'       => ['required', ...self::QUANTITY],
            'addons'                 => ['sometimes', 'array', 'max:50'],
            'addons.*.plan_position' => ['required', 'integer', 'min:0'],
            'addons.*.taken'         => ['required', 'boolean'],
            'addons.*.quantity'      => ['nullable', ...self::QUANTITY],
            'effective'              => ['required', Rule::in([CustomerSubscriptionChange::NOW, CustomerSubscriptionChange::RENEWAL])],
            'note'                   => ['nullable', 'string', 'max:500'],
        ];
    }

    public function attributes(): array
    {
        return [
            'lines.*.quantity'  => 'quantity',
            'addons.*.quantity' => 'quantity',
            'effective'         => 'when',
        ];
    }
}
