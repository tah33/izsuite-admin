<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\User\CustomerSubscriptionLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A billing period's usage (Doc 20 Phase F1), as a subscription's Usage card
 * shows it (CustomerUsagePeriods::of()): its number and days, whether it
 * is the one under way, and each metered line or usage-based add-on - its
 * metric, the usage approved and waiting for approval, what it includes, the
 * usage over it, its price and what that comes to.
 */
class CustomerUsagePeriodResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            // "SUB-00001/2" with its subscription's number, as its invoice is.
            'number'    => $this->resource['sequence'] + 1,
            'starts_on' => $this->resource['starts_on'],
            'ends_on'   => $this->resource['ends_on'],
            'current'   => $this->resource['current'],
            'lines'     => array_map(fn (array $usage) => $this->line($usage['line']) + [
                'used'       => $usage['used'],
                'waiting'    => $usage['waiting'],
                'included'   => $usage['included'],
                'over'       => $usage['over'],
                'unit_price' => $usage['unit_price'],
                'amount'     => $usage['amount'],
            ], $this->resource['lines']),
        ];
    }

    /** Which line - its id, whether it is an add-on - and its metric. */
    private function line(CustomerSubscriptionLine $line): array
    {
        return [
            'id'       => $line->id,
            'is_addon' => $line->is_addon,
            'metric'   => ['id' => $line->usageMetric?->id, 'name' => $line->usageMetric?->name, 'unit' => $line->usageMetric?->unit],
        ];
    }
}
