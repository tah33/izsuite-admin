<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\User\CustomerPlanLine;
use App\Models\User\CustomerPlanVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A plan's page (Doc 20 Phase A1): its form - its lines with their items'
 * names, and whether each item is still active - whether it has been active
 * (then its currency stays, and it is archived rather than deleted), and its
 * versions, newest first, each with who made it and what it charged.
 */
class CustomerPlanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'code'            => $this->code,
            'name'            => $this->name,
            'description'     => $this->description,
            'status'          => $this->status,
            'billing_model'   => $this->billing_model,
            'currency'        => $this->currency,
            'interval_count'  => $this->interval_count,
            'interval_unit'   => $this->interval_unit,
            'timing'          => $this->timing,
            'payment_terms'   => $this->payment_terms,
            'notes'           => $this->notes,
            'amount'          => $this->amount,
            'version'         => $this->version,
            'has_been_active' => $this->hasBeenActive(),
            'lines'           => $this->lines->map(fn (CustomerPlanLine $line) => [
                'id'            => $line->id,
                'item_id'       => $line->item_id,
                'item'          => $line->item?->name,
                'item_active'   => (bool) $line->item?->is_active,
                'description'   => $line->description,
                'billing_model' => $line->billing_model,
                'quantity'      => $line->quantity,
                'unit_price'    => $line->unit_price,
            ])->values()->all(),
            'versions'        => $this->versions->map(fn (CustomerPlanVersion $version) => [
                'version'        => $version->version,
                'made_at'        => $version->created_at?->toIso8601String(),
                'made_by'        => $version->creator?->name,
                'currency'       => $version->snapshot['currency'] ?? null,
                'amount'         => $version->snapshot['amount'] ?? null,
                'interval_count' => $version->snapshot['interval_count'] ?? null,
                'interval_unit'  => $version->snapshot['interval_unit'] ?? null,
                'timing'         => $version->snapshot['timing'] ?? null,
            ])->values()->all(),
        ];
    }
}
