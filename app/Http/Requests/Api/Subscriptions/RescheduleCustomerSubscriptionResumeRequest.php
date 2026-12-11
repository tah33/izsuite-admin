<?php

namespace App\Http\Requests\Api\Subscriptions;

use Illuminate\Foundation\Http\FormRequest;

/** A paused subscription's day to resume changed (Doc 20 Phase E2a) - none: resumed by hand. */
class RescheduleCustomerSubscriptionResumeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'resumes_on' => ['present', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    public function attributes(): array
    {
        return ['resumes_on' => 'day it resumes'];
    }
}
