<?php

namespace App\Http\Resources\Subscriptions;

use App\Enums\SalesDocumentStatus;
use App\Http\Resources\Concerns\HidesValues;
use App\Services\Sales\SalesDocumentRules;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A subscription's billing period and the invoice made for it (Doc 20 Phase
 * C1), as the Recurring Invoices page and a subscription's Invoices list it:
 * its number (its reference is its subscription's number and this), days,
 * billing day, how it stands and why, and its invoice - none once its draft
 * was deleted - with the other periods it bills, once combined (Phase C2).
 * Its subscription and customer only where they are read with
 * it (the Recurring Invoices page). The invoice's amounts are Sales values
 * (Doc 12 section 14). Phase E4a: the plan and version it was billed on.
 * Phase G3a: a payment reported through its invoice's link, while it waits.
 */
class CustomerSubscriptionPeriodResource extends JsonResource
{
    use HidesValues;

    /** Doc 20 Phase G1: the business's day, for its invoice's Overdue - none where that is not shown. */
    public function __construct($resource, private ?string $today = null)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $invoice = $this->invoice;

        return [
            'id'           => $this->id,
            // Phase D1: none for a trial's one-time charges - its reference "SUB-00001/Setup" - and (D2a) for partial days, "SUB-00001/Partial".
            'kind'         => $this->kind,
            // Phase D2b: a change's own row, its change's number - "SUB-00001/Change 1".
            'number'       => match (true) {
                $this->isPeriod() => $this->sequence + 1,
                $this->isChange() => $this->billedChanges->first()?->number,
                default           => null,
            },
            'subscription' => $this->whenLoaded('subscription', fn () => [
                'id'       => $this->subscription->id,
                'number'   => $this->subscription->number,
                'customer' => $this->subscription->contact?->name,
            ]),
            'starts_on'    => $this->starts_on?->toDateString(),
            'ends_on'      => $this->ends_on?->toDateString(),
            'bill_on'      => $this->bill_on?->toDateString(),
            'status'       => $this->status,
            'invoiced_on'  => $this->invoiced_on?->toDateString(),
            'late'         => $this->late,
            'sent_as'      => $this->sent_as,
            'note'         => $this->note,
            'made_by'      => $this->whenLoaded('maker', fn () => $this->maker?->name),
            // Phase E4a: the plan and version it was billed on, where read with it (a subscription's Invoices) - none kept before then.
            'plan'         => $this->whenLoaded('plan', fn () => $this->plan ? ['name' => $this->plan->name, 'version' => $this->plan_version] : null),
            // Phase C2: the other periods its combined invoice bills - "SUB-00003/2" - none on an invoice of its own.
            'with'         => $invoice?->relationLoaded('subscriptionPeriods')
                ? $invoice->subscriptionPeriods->reject(fn ($period) => $period->id === $this->id)->map(fn ($period) => "{$period->subscription?->number}/{$period->label()}")->values()->all()
                : [],
            'invoice'      => $invoice ? $this->hideValues('sales', [
                'id'             => $invoice->id,
                'number'         => $invoice->number,
                'status'         => $invoice->status->value,
                'payment_status' => $invoice->payment_status,
                'currency'       => $invoice->currency,
                'grand_total'    => $invoice->grand_total,
                'balance_due'    => $invoice->balance_due,
                // Phase G1: its due day and whether it is overdue, as Sales says - and, for Record Payment, its location and its total before tax.
                'due_date'       => $invoice->due_date,
                'overdue'        => $this->today !== null && (new SalesDocumentRules)->overdue($invoice, $this->today),
                'location_id'    => $invoice->location_id,
                'net_total'      => $invoice->net_total,
                // Phase G3a: a payment reported through its link, waiting - while it has something to pay.
                'report'         => $invoice->relationLoaded('subscriptionPaymentReport') && $invoice->subscriptionPaymentReport && $invoice->status === SalesDocumentStatus::Issued && (float) $invoice->balance_due > 0
                    ? new CustomerSubscriptionPaymentReportResource($invoice->subscriptionPaymentReport) : null,
            ], ['grand_total', 'balance_due', 'net_total', 'report']) : null,
        ];
    }
}
