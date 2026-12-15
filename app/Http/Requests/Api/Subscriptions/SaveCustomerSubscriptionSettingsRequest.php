<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionSetting;
use App\Services\Api\Subscriptions\CustomerSubscriptionRenewals;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Settings → Customer Subscriptions (Doc 20 Phases A1, B1 and C1): the prefix
 * of the subscriptions' numbers, what a new plan starts with - its billing
 * interval (so many days, weeks, months or years) and timing - how a new
 * subscription's invoices are made, what a missed period's invoice is made
 * as, and whether a customer's subscriptions billed the same day share one
 * invoice (each of the last three, none sent: as it was).
 */
class SaveCustomerSubscriptionSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'subscription_prefix'    => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9\/-]+$/'],
            'default_interval_unit'  => ['required', Rule::in(array_keys(CustomerPlan::UNITS))],
            'default_interval_count' => ['required', 'integer', 'min:1', 'max:'.(CustomerPlan::UNITS[$this->input('default_interval_unit')] ?? 366)],
            'default_timing'         => ['required', Rule::in(CustomerPlan::TIMINGS)],
            'default_invoice_method' => ['sometimes', Rule::in(CustomerSubscription::INVOICE_METHODS)],
            'missed_invoices'        => ['sometimes', Rule::in(CustomerSubscriptionSetting::MISSED_RULES)],
            'consolidate_invoices'   => ['sometimes', 'boolean'],
            'trial_notice_days'      => ['sometimes', 'integer', 'min:0', 'max:30'],
            'default_proration'      => ['sometimes', Rule::in(CustomerPlan::PRORATIONS)],
            // Phase E3a: whether a plan change needs the customer's confirmation.
            'plan_change_confirmation' => ['sometimes', 'boolean'],
            // Phase E4a: how many days ahead a price change is told at least.
            'price_change_notice_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            // Phase E4b: how many days before a renewal its customer is reminded, and whether a renewal by hand needs their confirmation.
            'renewal_notice_days'      => ['sometimes', 'integer', 'min:0', 'max:'.CustomerSubscriptionRenewals::MOST_NOTICE_DAYS],
            'renewal_confirmation'     => ['sometimes', 'boolean'],
            // Phase G2a: up to 6 days after an invoice's due day, each once - none: not reminded.
            'reminder_days'            => ['sometimes', 'array', 'max:6'],
            'reminder_days.*'          => ['integer', 'min:1', 'max:365', 'distinct'],
            // Phase G2b: none - never.
            'suspend_after_days'       => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
            'cancel_after_days'        => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
            // Phase H2a: what a customer may answer from their portal.
            'portal_price_answers'     => ['sometimes', 'boolean'],
            'portal_renewals'          => ['sometimes', 'boolean'],
            // Phase H2b: and cancel from it.
            'portal_cancellations'     => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            'subscription_prefix'    => 'prefix',
            'default_interval_unit'  => 'interval',
            'default_interval_count' => 'interval',
            'default_timing'         => 'timing',
            'default_invoice_method' => 'invoices',
            'missed_invoices'        => 'missed invoices',
            'default_proration'      => 'proration',
        ];
    }

    public function messages(): array
    {
        return [
            'subscription_prefix.regex' => 'Use letters, digits, dashes and slashes.',
            'trial_notice_days.integer' => 'Enter whole days, from 0 to 30.',
            'trial_notice_days.min'     => 'Enter whole days, from 0 to 30.',
            'trial_notice_days.max'     => 'Enter whole days, from 0 to 30.',
            'price_change_notice_days.integer' => 'Enter whole days, from 0 to 365.',
            'price_change_notice_days.min'     => 'Enter whole days, from 0 to 365.',
            'price_change_notice_days.max'     => 'Enter whole days, from 0 to 365.',
            'renewal_notice_days.integer'      => 'Enter whole days, from 0 to 365.',
            'renewal_notice_days.min'          => 'Enter whole days, from 0 to 365.',
            'renewal_notice_days.max'          => 'Enter whole days, from 0 to 365.',
            'reminder_days.array'              => 'Enter the days as numbers, such as 1, 7, 14.',
            'reminder_days.max'                => 'Enter up to 6 days.',
            'reminder_days.*.integer'          => 'Enter whole days, from 1 to 365, such as 1, 7, 14.',
            'reminder_days.*.min'              => 'Enter whole days, from 1 to 365, such as 1, 7, 14.',
            'reminder_days.*.max'              => 'Enter whole days, from 1 to 365, such as 1, 7, 14.',
            'reminder_days.*.distinct'         => 'Enter each day once.',
            'suspend_after_days.integer'       => 'Enter whole days, from 1 to 365 - or leave it empty: never.',
            'suspend_after_days.min'           => 'Enter whole days, from 1 to 365 - or leave it empty: never.',
            'suspend_after_days.max'           => 'Enter whole days, from 1 to 365 - or leave it empty: never.',
            'cancel_after_days.integer'        => 'Enter whole days, from 1 to 365 - or leave it empty: never.',
            'cancel_after_days.min'            => 'Enter whole days, from 1 to 365 - or leave it empty: never.',
            'cancel_after_days.max'            => 'Enter whole days, from 1 to 365 - or leave it empty: never.',
        ];
    }
}
