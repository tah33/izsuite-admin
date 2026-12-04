<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One version of a plan (Doc 20 Phases A1 and A2): who made it and when, and
 * the plan's terms, lines and add-ons as they were. A version kept before
 * Phase A2 has no add-ons, and its lines no tiers or usage.
 */
class CustomerPlanVersionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $snapshot = $this->snapshot;

        return [
            'version'        => $this->version,
            'made_at'        => $this->created_at?->toIso8601String(),
            'made_by'        => $this->creator?->name,
            'code'           => $snapshot['code'] ?? null,
            'name'           => $snapshot['name'] ?? null,
            'description'    => $snapshot['description'] ?? null,
            'currency'       => $snapshot['currency'] ?? null,
            'interval_count' => $snapshot['interval_count'] ?? null,
            'interval_unit'  => $snapshot['interval_unit'] ?? null,
            'timing'         => $snapshot['timing'] ?? null,
            'payment_terms'  => $snapshot['payment_terms'] ?? null,
            'notes'          => $snapshot['notes'] ?? null,
            'billing_model'  => $snapshot['billing_model'] ?? null,
            'amount'         => $snapshot['amount'] ?? null,
            'lines'          => array_map(fn (array $line) => $this->line($line), $snapshot['lines'] ?? []),
            'addons'         => array_map(fn (array $line) => $this->line($line), $snapshot['addons'] ?? []),
        ];
    }

    private function line(array $line): array
    {
        return [
            'item'              => $line['item'] ?? null,
            'description'       => $line['description'] ?? null,
            'billing_model'     => $line['billing_model'] ?? null,
            'usage_metric'      => $line['usage_metric'] ?? null,
            'usage_unit'        => $line['usage_unit'] ?? null,
            'quantity'          => $line['quantity'] ?? null,
            'included_quantity' => $line['included_quantity'] ?? null,
            'unit_price'        => $line['unit_price'] ?? null,
            'tiers'             => $line['tiers'] ?? [],
            'discountable'      => $line['discountable'] ?? true,
            'amount'            => $line['amount'] ?? null,
        ];
    }
}
