<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\User\CustomerSubscriptionLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A subscription's page (Doc 20 Phases B1 and B2): its customer, plan and
 * the plan version it took, location, salesperson and team, own billing
 * address (none: its customer's) and terms; its lines and the add-ons taken,
 * each with its place in the plan version; its discount and what each period
 * comes to after it; its schedule (CustomerSubscriptionService::schedule());
 * and, once active, who activated it, when, from where and how the customer
 * agreed.
 */
class CustomerSubscriptionResource extends JsonResource
{
    /** @param  array<string, mixed>  $schedule */
    public function __construct($resource, private array $schedule = [])
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'id'                 => $this->id,
            'number'             => $this->number,
            'status'             => $this->status,
            'contact'            => ['id' => $this->contact_id, 'name' => $this->contact?->name],
            'plan'               => ['id' => $this->customer_plan_id, 'code' => $this->plan?->code, 'name' => $this->plan?->name],
            'plan_version'       => $this->plan_version,
            'location'           => ['id' => $this->location_id, 'name' => $this->location?->name],
            'salesperson'        => $this->salesperson ? ['id' => $this->salesperson->id, 'name' => trim("{$this->salesperson->first_name} {$this->salesperson->last_name}")] : null,
            'sales_team'         => $this->salesTeam ? ['id' => $this->salesTeam->id, 'name' => $this->salesTeam->name] : null,
            'billing_address'    => $this->billing_address,
            'currency'           => $this->currency,
            'start_date'         => $this->start_date?->toDateString(),
            'anchor_date'        => $this->anchor_date?->toDateString(),
            'interval_count'     => $this->interval_count,
            'interval_unit'      => $this->interval_unit,
            'timing'             => $this->timing,
            'invoice_method'     => $this->invoice_method,
            'payment_terms'      => $this->payment_terms,
            'customer_reference' => $this->customer_reference,
            'notes'              => $this->notes,
            'discount_type'      => $this->discount_type,
            'discount_value'     => $this->discount_value,
            'discount_amount'    => $this->discount_amount,
            'amount'             => $this->amount,
            'schedule'           => $this->schedule,
            'activated_at'       => $this->activated_at?->toIso8601String(),
            'activated_by'       => $this->activator ? trim("{$this->activator->first_name} {$this->activator->last_name}") : null,
            'activation_source'  => $this->activation_source,
            'agreement'          => $this->agreement,
            'lines'              => $this->lines->map(fn (CustomerSubscriptionLine $line) => $this->line($line))->values()->all(),
            'addons'             => $this->addons->map(fn (CustomerSubscriptionLine $line) => $this->line($line))->values()->all(),
        ];
    }

    private function line(CustomerSubscriptionLine $line): array
    {
        return [
            'plan_position'     => $line->plan_position,
            'item'              => $line->item?->name,
            'description'       => $line->description,
            'billing_model'     => $line->billing_model,
            'usage_metric'      => $line->usageMetric?->name,
            'usage_unit'        => $line->usageMetric?->unit,
            'quantity'          => $line->quantity,
            'included_quantity' => $line->included_quantity,
            'unit_price'        => $line->unit_price,
            'tiers'             => $line->tiers ?? [],
            'discountable'      => $line->discountable,
            'amount'            => $line->amount,
        ];
    }
}
