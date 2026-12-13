<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\User\CustomerPlanLine;
use App\Models\User\CustomerPlanVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A plan's page (Doc 20 Phases A1 and A2): its form - its lines and add-ons
 * with their items' names, whether each item is still active, a metered
 * one's usage metric and unit, and a tiered one's tiers - whether it has been
 * active (then its currency stays, and it is archived rather than deleted),
 * and its versions, newest first, each with who made it and what it charged.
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
            'trial_days'      => $this->trial_days,
            'trial_auto_convert' => $this->trial_auto_convert,
            'trial_charges'   => $this->trial_charges,
            'proration'       => $this->proration,
            'term_periods'    => $this->term_periods,
            'renewal'         => $this->renewal,
            'renewal_price'   => $this->renewal_price,
            'amount'          => $this->amount,
            'one_time_amount' => $this->one_time_amount,
            'version'         => $this->version,
            'has_been_active' => $this->hasBeenActive(),
            'lines'           => $this->lines->map(fn (CustomerPlanLine $line) => $this->line($line))->values()->all(),
            'addons'          => $this->addons->map(fn (CustomerPlanLine $line) => $this->line($line))->values()->all(),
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

    private function line(CustomerPlanLine $line): array
    {
        return [
            'id'                => $line->id,
            'item_id'           => $line->item_id,
            'item'              => $line->item?->name,
            'item_active'       => (bool) $line->item?->is_active,
            'description'       => $line->description,
            'billing_model'     => $line->billing_model,
            'charge_kind'       => $line->charge_kind,
            'usage_metric_id'   => $line->usage_metric_id,
            'usage_metric'      => $line->usageMetric?->name,
            'usage_unit'        => $line->usageMetric?->unit,
            'quantity'          => $line->quantity,
            'included_quantity' => $line->included_quantity,
            'unit_price'        => $line->unit_price,
            'tiers'             => $line->tiers ?? [],
            'discountable'      => $line->discountable,
        ];
    }
}
