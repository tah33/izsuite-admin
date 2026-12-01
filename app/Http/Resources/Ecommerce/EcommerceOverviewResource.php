<?php

namespace App\Http\Resources\Ecommerce;

use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * eCommerce in a period (Doc 19 Phase J1), as its Overview and the
 * Dashboard's eCommerce card show it - EcommerceOverviewService::figures():
 * its days and the base currency, the orders placed and cancelled, its sales
 * and average order, the orders waiting for payment and for delivery (each
 * listed on the Overview, each with the status it waits on), carts
 * abandoned and recovered, returns and refunds, and the top products. The
 * Overview's days too.
 */
class EcommerceOverviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $figures = $this->resource;
        $waiting = fn (array $part, string $status) => [
            'count'  => $part['count'],
            ...($figures['lists'] ? ['orders' => $part['orders']->map(fn ($row) => [
                'id'        => (int) $row->id,
                'number'    => $row->number,
                'customer'  => json_decode((string) $row->customer, true)['name'] ?? null,
                'currency'  => $row->currency,
                'total'     => Decimal::round((string) $row->grand_total),
                'status'    => $row->{$status},
                'placed_at' => $row->placed_at ? CarbonImmutable::parse($row->placed_at, 'UTC')->toIso8601String() : null,
            ])->values()->all()] : []),
        ];

        return [
            // The Overview's days; the Dashboard has its own.
            ...($figures['lists'] ? ['from' => $figures['from'], 'to' => $figures['to']] : []),
            'currency'            => $figures['currency'],
            'orders'              => $figures['orders'],
            'sales'               => $figures['sales'],
            'awaiting_payment'    => $waiting($figures['awaiting_payment'], 'payment_status'),
            'awaiting_fulfilment' => $waiting($figures['awaiting_fulfilment'], 'fulfilment_status'),
            'carts'               => $figures['carts'],
            'returns'             => $figures['returns'],
            'top_products'        => array_map(fn ($row) => ['name' => $row->name, 'quantity' => bcadd((string) $row->quantity, '0', 3), 'amount' => Decimal::round((string) $row->amount)], $figures['top_products']),
        ];
    }
}
