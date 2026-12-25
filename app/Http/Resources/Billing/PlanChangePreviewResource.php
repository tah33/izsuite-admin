<?php

namespace App\Http\Resources\Billing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a plan change would do, shown before it is made (Doc 13 section 13 -
 * SubscriptionChanges::preview): up - its price, less the credit for the
 * unused part of the paid period, plus the tax on the rest, due now - or
 * down, on the day the paid period ends.
 *
 * @property array $resource
 */
class PlanChangePreviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'kind'         => $this->resource['kind'],
            'package'      => $this->resource['package']->name,
            'cycle'        => $this->resource['cycle'],
            'currency'     => $this->resource['currency'],
            'amount'       => $this->resource['amount'],
            'credit'       => $this->resource['credit'],
            // izSuite's credit to the business, taken off before tax (Doc 15 Phase C2b)
            'adjustment'   => $this->resource['adjustment'] ?? '0.00',
            'tax'          => SubscriptionTaxLineResource::of($this->resource['tax']),
            'total'        => $this->resource['total'],
            'effective_on' => $this->resource['effective_on'],
            // Down: the apps it turns off then - or back to Lite - with what each stops, to review first where any does (Doc 20 Phase J5b)
            'apps'         => $this->resource['apps'],
            'review'       => $this->resource['review'],
            // Down: the users, locations and files it would have over the new plan's limits (section 13's impact summary)
            'over'         => $this->resource['over'],
        ];
    }
}
