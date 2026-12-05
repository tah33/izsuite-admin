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
 */
class CustomerSubscriptionChangeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $invoice = $this->billedPeriod?->invoice;
        $person  = fn ($user) => $user ? trim("{$user->first_name} {$user->last_name}") : null;

        return [
            'id'               => $this->id,
            'number'           => $this->number,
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
            'made_by'          => $person($this->maker),
            'made_at'          => $this->created_at?->toIso8601String(),
            'cancelled_by'     => $person($this->canceller),
            'cancelled_at'     => $this->cancelled_at?->toIso8601String(),
        ];
    }
}
