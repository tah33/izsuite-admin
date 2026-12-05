<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What cancelling a subscription would do (Doc 20 Phase E1): the first day
 * it is not billed, and the credit of its unused days - their days of the
 * period, what they come to before tax and the invoice it is a credit note
 * of, or why none: its plan does not prorate, it is billed in arrears, no
 * day of a period is left unused, or (not yet invoiced) why it waits.
 */
class CustomerSubscriptionCancellationPreviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $quote  = $this->resource;
        $credit = $quote['credit'];

        return [
            'when'        => $quote['when'],
            'cancels_on'  => $quote['cancels_on'],
            'offered'     => $quote['offered'],
            'not_offered' => $quote['not_offered'],
            'credit'      => $credit === null ? null : [
                'reference' => $credit['period']['reference'],
                'days'      => $credit['period']['days'],
                'of_days'   => $credit['period']['of_days'],
                'ends_on'   => $credit['period']['ends_on'],
                'amount'    => $credit['amount'],
                'invoice'   => $credit['invoice']?->number,
                // Why none is worked out yet: its period not invoiced, or its invoice a draft - made as it is cancelled, if it can be then.
                'waiting'   => $credit['why'],
            ],
        ];
    }
}
