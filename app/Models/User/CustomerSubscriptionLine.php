<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line of a customer's subscription, or an add-on its customer took (Doc 20
 * sections 20.8 and 20.9 - Phase B1): a copy of its plan version's line - its
 * item, words, billing model, usage metric and included usage, price, tiers
 * and whether a subscription's discount applies to it - at the quantity the
 * subscription takes of it, where its model is per unit or tiered. Its
 * plan_position is its place among the version's lines or add-ons. Its
 * amount is what it comes to each period (once, for a one-time add-on), none
 * for metered usage.
 */
class CustomerSubscriptionLine extends Model
{
    protected $fillable = [
        'is_addon',
        'plan_position',
        'item_id',
        'description',
        'billing_model',
        'charge_kind',
        'usage_metric_id',
        'quantity',
        'included_quantity',
        'unit_price',
        'tiers',
        'discountable',
        'amount',
        'position',
    ];

    protected $attributes = [
        'is_addon'     => false,
        'quantity'     => '1.000',
        'discountable' => true,
        'position'     => 1,
    ];

    protected $casts = [
        'is_addon'          => 'boolean',
        'plan_position'     => 'integer',
        'quantity'          => 'decimal:3',
        'included_quantity' => 'decimal:3',
        'unit_price'        => 'decimal:2',
        'tiers'             => 'array',
        'discountable'      => 'boolean',
        'amount'            => 'decimal:2',
        'position'          => 'integer',
    ];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(CustomerSubscription::class, 'customer_subscription_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function usageMetric(): BelongsTo
    {
        return $this->belongsTo(CustomerUsageMetric::class, 'usage_metric_id');
    }
}
