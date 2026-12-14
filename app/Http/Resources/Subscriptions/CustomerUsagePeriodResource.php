<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\CustomerUsageMetric;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A billing period's usage (Doc 20 Phase F1), as a subscription's Usage card
 * shows it (CustomerUsagePeriods::of()): its number and days, whether it
 * is the one under way, and each metered line or usage-based add-on - its
 * metric, the usage approved and waiting for approval, what it includes, the
 * usage over it, its price and what that comes to. Phase F2: whether its
 * usage is billed - on which invoice, none for nothing over what it includes.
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
            'billed'    => $this->billed($this->resource['billed']),
            'lines'     => array_map(fn (array $usage) => $this->line($usage['line'], $usage['metric']) + [
                'used'       => $usage['used'],
                'waiting'    => $usage['waiting'],
                'included'   => $usage['included'],
                'over'       => $usage['over'],
                'unit_price' => $usage['unit_price'],
                'amount'     => $usage['amount'],
            ], $this->resource['lines']),
        ];
    }

    /** Which line - its id, whether it is an add-on - and its metric, as its period bills it. */
    private function line(array $line, ?CustomerUsageMetric $metric): array
    {
        return [
            'id'       => $line['line_id'],
            'is_addon' => $line['addon'],
            'metric'   => ['id' => $line['metric_id'], 'name' => $metric?->name, 'unit' => $metric?->unit],
        ];
    }

    /** Billed by $by - on its invoice, a draft's number none; none billed: nothing over what it includes. Null: not billed. */
    private function billed(?CustomerSubscriptionPeriod $by): ?array
    {
        return $by === null ? null : ['invoice' => $by->invoice ? ['id' => $by->invoice->id, 'number' => $by->invoice->number] : null];
    }
}
