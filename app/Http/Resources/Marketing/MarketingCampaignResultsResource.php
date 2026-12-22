<?php

namespace App\Http\Resources\Marketing;

use App\Http\Resources\Concerns\HidesValues;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A campaign's results (Doc 21 Phase D2a, 21.17): the storefront orders and
 * issued invoices it brought, their sales in base currency, the customers
 * whose first sale it was, the share of its e-mails that brought one, and
 * its ten latest - each by link or by the attribution period. What they
 * came to is null for whoever may not see Sales' values (Phase I3a).
 */
class MarketingCampaignResultsResource extends JsonResource
{
    use HidesValues;

    public function toArray(Request $request): array
    {
        $results = $this->resource;

        return $this->hideValues('sales', [
            'sent'          => $results['sent'],
            'days'          => $results['days'],
            'orders'        => $results['orders'],
            'invoices'      => $results['invoices'],
            'sales'         => ['amount' => $results['sales'], 'currency' => $results['currency']],
            'new_customers' => $results['new_customers'],
            'conversion'    => ['converted' => $results['converted'], 'rate' => $results['rate']],
            'latest'        => $results['latest']->map(fn (array $purchase) => $this->hideValues('sales', [
                'kind'    => $purchase['kind'],
                'id'      => $purchase['id'],
                'number'  => $purchase['number'],
                'contact' => $purchase['contact'],
                'date'    => $purchase['at']?->toIso8601String(),
                'value'   => $purchase['value'],
                'method'  => $purchase['method'],
            ], ['value']))->values(),
        ], ['sales']);
    }
}
