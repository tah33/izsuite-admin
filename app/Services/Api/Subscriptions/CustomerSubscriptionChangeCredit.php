<?php

namespace App\Services\Api\Subscriptions;

use App\Enums\SalesDocumentStatus;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\SalesDocument;
use App\Models\User\SalesDocumentLine;
use App\Services\Api\Sales\CreditNoteLines;
use App\Services\Api\Sales\RefusesConflicts;

/**
 * Where a subscription's change made today is billed against (Doc 20
 * section 20.17 - Phase D2b): the billing period it falls in must have been
 * invoiced, as a change prorates against what that invoice billed; and its
 * credits are a credit note of that invoice's lines - the subscription
 * line's at its unit price - so the invoice must be issued, each line found,
 * with enough left to credit (CreditNoteLines checks it again as it is made).
 */
class CustomerSubscriptionChangeCredit
{
    use RefusesConflicts;

    public function __construct(protected CreditNoteLines $creditNoteLines) {}

    /** Refused unless $period (CustomerSubscriptionChangeQuote) was invoiced - its invoice made, not void - or had nothing to bill. */
    public function checkInvoiced(CustomerSubscription $subscription, array $period): void
    {
        $row     = $period['row'];
        $invoice = $row?->invoice;
        $billed  = $row !== null && ($row->status === CustomerSubscriptionPeriod::NOTHING
            || ($row->status === CustomerSubscriptionPeriod::INVOICED && $invoice !== null && $invoice->status !== SalesDocumentStatus::Void));

        if (! $billed) {
            $this->refuse("{$period['reference']} is not invoiced: invoice it first, or make the change at its next renewal.");
        }
    }

    /**
     * The credit note of $credits (CustomerSubscriptionChangeQuote's credit
     * adjustments): the period's invoice, and a line for each - the invoice
     * line it lessens, at the units fewer and their prorated unit price, with
     * its own words and discount.
     *
     * @return array{invoice: SalesDocument, lines: list<array<string, mixed>>}
     */
    public function lines(CustomerSubscription $subscription, array $period, array $credits): array
    {
        $row     = $period['row'];
        $invoice = $row->invoice;

        if ($invoice === null) {
            $this->refuse("{$period['reference']} billed nothing to credit: make the change at its next renewal.");
        }

        if ($invoice->status === SalesDocumentStatus::Draft) {
            $this->refuse("{$period['reference']}'s invoice is a draft for review: issue it in Sales first, or make the change at its next renewal.");
        }

        $invoice->loadMissing('lines');
        $left  = $this->creditNoteLines->remaining($invoice);
        // Phase F2: never its usage - billed for what was used, so nothing of it is unused.
        $ours  = $invoice->lines->filter(fn (SalesDocumentLine $line) => (int) $line->customer_subscription_period_id === (int) $row->id && $line->customer_subscription_charge !== 'usage');
        $lines = [];

        foreach ($credits as $credit) {
            $priced = fn (SalesDocumentLine $line) => bccomp((string) $line->unit_price, (string) $credit['full_price'], 2) === 0;
            // Its own line; on an invoice made before lines were linked (Phase D2b), its item's.
            $source = $ours->first(fn (SalesDocumentLine $line) => (int) $line->customer_subscription_line_id === (int) $credit['line_id'] && $priced($line))
                ?? $ours->first(fn (SalesDocumentLine $line) => $line->customer_subscription_line_id === null && (int) $line->item_id === (int) $credit['item_id'] && $priced($line));

            if ($source === null) {
                $this->refuse("{$invoice->number} has no line of {$credit['name']} for {$period['reference']} to credit: credit it in Sales, or make the change at its next renewal.");
            }

            if (bccomp((string) $credit['quantity'], (string) $source->quantity, 3) > 0) {
                $this->refuse('Only '.$this->plain((string) $source->quantity)." of {$credit['name']} were invoiced for {$period['reference']}: lower it by that many at most today, or make the change at its next renewal.");
            }

            $remaining = $left[$source->id]['remaining_amount'] ?? '0.00';

            if (bccomp((string) $credit['net'], $remaining, 2) > 0) {
                $this->refuse("Only {$invoice->currency} {$remaining} of {$credit['name']} on {$invoice->number} is left to credit: make the change at its next renewal.");
            }

            $lines[] = [
                'source_line_id' => $source->id,
                'quantity'       => $credit['quantity'],
                'unit_price'     => $credit['unit_price'],
                'description'    => $credit['description'],
                'discount'       => $credit['discount'],
            ];
        }

        return ['invoice' => $invoice, 'lines' => $lines];
    }

    /** "2.000" as a person writes it: "2". */
    private function plain(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }
}
