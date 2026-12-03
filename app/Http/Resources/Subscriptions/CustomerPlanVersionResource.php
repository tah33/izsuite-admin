<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One version of a plan (Doc 20 Phase A1): who made it and when, and the plan's terms and lines as they were. */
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
            'lines'          => array_map(fn (array $line) => [
                'item'          => $line['item'] ?? null,
                'description'   => $line['description'] ?? null,
                'billing_model' => $line['billing_model'] ?? null,
                'quantity'      => $line['quantity'] ?? null,
                'unit_price'    => $line['unit_price'] ?? null,
                'amount'        => $line['amount'] ?? null,
            ], $snapshot['lines'] ?? []),
        ];
    }
}
