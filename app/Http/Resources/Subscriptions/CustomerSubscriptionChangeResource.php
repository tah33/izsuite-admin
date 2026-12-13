<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A change of a subscription's quantities and add-ons, as its page lists it
 * (Doc 20 Phase D2b): scheduled, made or cancelled, when it takes effect,
 * what it changed, the days it prorated, its charges - with the invoice that
 * billed them, none while they wait for its next - and its credits with
 * their credit note, why, and who made or cancelled it.
 *
 * Phase E3a: a plan change's kind, the plans it left and took, whether it
 * bills more or less each period, the customer's confirmation, and why its
 * credit or charges were not made as it took effect. Phase E3b: to a plan
 * billed at another interval or timing, how it was billed and is. Phase
 * E4a: a price change's versions, whether it asked its customer to accept
 * it, their answer - how, and who recorded it - and how they were told.
 */
class CustomerSubscriptionChangeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $invoice = $this->billedPeriod?->invoice;
        $person  = fn ($user) => $user ? trim("{$user->first_name} {$user->last_name}") : null;
        $plan    = fn ($plan) => $plan ? ['name' => $plan->name] : null;

        return [
            'id'               => $this->id,
            'number'           => $this->number,
            'kind'             => $this->kind,
            'status'           => $this->status,
            'effective'        => $this->effective,
            'effective_on'     => $this->effective_on?->toDateString(),
            'lines'            => array_map(fn (array $line) => ['name' => $line['name'], 'from' => $line['from'], 'to' => $line['to']], $this->lines ?? []),
            // The days it prorated - none: nothing prorated.
            'days'             => $this->days,
            'charge_amount'    => $this->charge_amount,
            'credit_amount'    => $this->credit_amount,
            'invoice'          => $invoice ? ['id' => $invoice->id, 'number' => $invoice->number] : null,
            'credit_note'      => $this->creditNote ? ['id' => $this->creditNote->id, 'number' => $this->creditNote->number] : null,
            'note'             => $this->note,
            // Phase E3a: a plan change's - none on a change of its quantities and add-ons.
            'from_plan'        => $plan($this->fromPlan),
            'to_plan'          => $plan($this->toPlan),
            'direction'        => $this->direction,
            'from_amount'      => $this->from_amount,
            'to_amount'        => $this->to_amount,
            'from_billing'     => $this->billedOtherwise() ? $this->billing('from') : null,
            'to_billing'       => $this->billedOtherwise() ? $this->billing('to') : null,
            'confirmed'        => (bool) $this->confirmed,
            'confirmation'     => $this->confirmation,
            'billing_note'     => $this->billing_note,
            // Phase E4a: a price change's - none on another kind.
            'from_version'     => $this->isPriceChange() ? $this->from_plan_version : null,
            'to_version'       => $this->isPriceChange() ? $this->to_plan_version : null,
            'needs_answer'     => (bool) $this->needs_answer,
            'answer'           => $this->answer,
            'answer_how'       => $this->answer_how,
            'answered_by'      => $person($this->answerer),
            'notice'           => $this->notice,
            'made_by'          => $person($this->maker),
            'made_at'          => $this->created_at?->toIso8601String(),
            'cancelled_by'     => $person($this->canceller),
            'cancelled_at'     => $this->cancelled_at?->toIso8601String(),
        ];
    }
}
