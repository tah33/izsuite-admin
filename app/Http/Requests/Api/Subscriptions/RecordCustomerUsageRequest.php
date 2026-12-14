<?php

namespace App\Http\Requests\Api\Subscriptions;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A subscription's usage recorded (Doc 20 Phase F1): of which of the metrics
 * it meters, the day it was used, how much - more than 0, to 3 places - and
 * the business's own reference and a note, where given. Whether it meters
 * that metric, and was billed that day, is the service's to say.
 */
class RecordCustomerUsageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'usage_metric_id' => ['required', 'integer'],
            'used_on'         => ['required', 'date_format:Y-m-d'],
            'quantity'        => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999999.999'],
            'reference'       => ['nullable', 'string', 'max:100'],
            'note'            => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'usage_metric_id.required' => 'Choose what was used.',
            'used_on.required'         => 'Enter the day it was used.',
            'used_on.date_format'      => 'Enter the day it was used.',
            'quantity.required'        => 'Enter how much was used.',
            'quantity.decimal'         => 'Enter how much was used to no more than 3 decimal places.',
            'quantity.gt'              => 'Enter more than 0.',
        ];
    }

    public function attributes(): array
    {
        return ['usage_metric_id' => 'metric', 'used_on' => 'day', 'quantity' => 'quantity'];
    }
}
