<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Settings → Customer Subscriptions (Doc 20 Phases A1 to C2), as its form shows and saves them. */
class CustomerSubscriptionSettingsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'subscription_prefix'    => $this->subscription_prefix,
            'default_interval_count' => (int) $this->default_interval_count,
            'default_interval_unit'  => $this->default_interval_unit,
            'default_timing'         => $this->default_timing,
            'default_invoice_method' => $this->default_invoice_method,
            'missed_invoices'        => $this->missed_invoices,
            'consolidate_invoices'   => (bool) $this->consolidate_invoices,
            'trial_notice_days'      => (int) $this->trial_notice_days,
            'default_proration'      => $this->default_proration,
            // Phase E3a.
            'plan_change_confirmation' => (bool) $this->plan_change_confirmation,
            // Phase E4a.
            'price_change_notice_days' => (int) $this->price_change_notice_days,
            // Phase E4b.
            'renewal_notice_days'      => (int) $this->renewal_notice_days,
            'renewal_confirmation'     => (bool) $this->renewal_confirmation,
            // Phase G2a: the days after an invoice's due day its customer is reminded.
            'reminder_days'            => $this->resource->reminderDays(),
            // Phase G2b: none - never.
            'suspend_after_days'       => $this->resource->suspend_after_days,
            'cancel_after_days'        => $this->resource->cancel_after_days,
            // Phase H2a: what a customer may answer from their portal.
            'portal_price_answers'     => (bool) $this->portal_price_answers,
            'portal_renewals'          => (bool) $this->portal_renewals,
            // Phase H2b: and cancel from it.
            'portal_cancellations'     => (bool) $this->portal_cancellations,
        ];
    }
}
