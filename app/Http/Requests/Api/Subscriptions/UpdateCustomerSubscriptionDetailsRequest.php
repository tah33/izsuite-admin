<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Http\Requests\Api\Subscriptions\Concerns\ChecksSubscriptionDetails;
use Illuminate\Foundation\Http\FormRequest;

/**
 * An active subscription's details changed (Doc 20 Phase B2), under Edit
 * Active Subscriptions: how its invoices are made, payment terms, salesperson
 * and team, billing address, reference and notes - its terms as activated.
 */
class UpdateCustomerSubscriptionDetailsRequest extends FormRequest
{
    use ChecksSubscriptionDetails;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->detailRules();
    }

    public function attributes(): array
    {
        return [
            'invoice_method' => 'invoices',
        ];
    }
}
