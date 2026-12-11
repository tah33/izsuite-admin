<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * What pausing a subscription would do (Doc 20 Phase E2a): from today, the
 * day it is expected to resume, and its invoices meanwhile - its billing
 * stopped: its next period begun before today, still billed; those that
 * begin while it is paused, not billed (until and periods none: until it is
 * resumed by hand); its next invoice once it resumes on its day. Its
 * billing continued: its next invoice, as before. Phase E2b: its term
 * extended - the period it is paused in, going on after it resumes for the
 * days it has left (until and days none: by the days it is paused). Phase
 * E2c: its prorated adjustment - the credit of the period it is paused in,
 * made now (amount before tax; none: nothing to credit), a charge waiting
 * for its next invoice cut short, the period billed in arrears for its days
 * not paused, and the rest of the period it resumes in charged as it resumes
 * (none: resumed by hand, or nothing to charge) - and how its plan bills it.
 */
class CustomerSubscriptionPausePreviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $quote = $this->resource;

        return [
            'paused_on'    => $quote['paused_on'],
            'resumes_on'   => $quote['resumes_on'],
            'billing'      => $quote['billing'],
            'access'       => $quote['access'],
            'still_billed' => $quote['still_billed'],
            'not_billed'   => $quote['not_billed'],
            'extended'     => $quote['extended'],
            'next_invoice' => $quote['next_invoice'],
            'adjustment'   => $quote['adjustment'] === null ? null : $this->adjustment($quote['adjustment']),
        ];
    }

    private function adjustment(array $adjustment): array
    {
        $credit = $adjustment['credit'];
        $cut    = $adjustment['cut'];

        return [
            'credit'       => $credit === null || $credit['lines'] === [] ? null : [
                'reference' => $credit['period']['reference'],
                'days'      => $credit['period']['days'],
                'of_days'   => $credit['period']['of_days'],
                'ends_on'   => $credit['period']['ends_on'],
                'invoice'   => $credit['invoice']?->number,
                'amount'    => $credit['amount'],
            ],
            'not_credited' => $credit !== null && $credit['lines'] === [] ? $credit['why'] : null,
            'cut'          => $cut === null ? null : ['until' => $cut['until'], 'days' => $cut['days']],
            'kept'         => $adjustment['kept'],
            'charge'       => $adjustment['charge'] === null ? null : Arr::only($adjustment['charge'], ['reference', 'from', 'until', 'days', 'of_days', 'amount']),
            'charged'      => $adjustment['charged'],
        ];
    }
}
