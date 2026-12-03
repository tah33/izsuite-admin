<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line of a subscription plan (Doc 20 section 20.8 - Phase A1): a product
 * or service the plan bills each period, with its own words when the item's
 * name is not enough, and its billing model - a fixed price for its quantity
 * (Fixed Price), or a price per unit of the subscription's quantity, which
 * starts at its quantity (Per-Unit Quantity). Its tax is its item's (20.30).
 */
class CustomerPlanLine extends Model
{
    /** A line's billing models (20.7): Phase A2 adds the tiers and metered usage. */
    public const MODELS = [CustomerPlan::FIXED, CustomerPlan::PER_UNIT];

    protected $fillable = [
        'item_id',
        'description',
        'billing_model',
        'quantity',
        'unit_price',
        'position',
    ];

    protected $attributes = [
        'billing_model' => CustomerPlan::FIXED,
        'quantity'      => '1.000',
        'position'      => 1,
    ];

    protected $casts = [
        'quantity'   => 'decimal:3',
        'unit_price' => 'decimal:2',
        'position'   => 'integer',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(CustomerPlan::class, 'customer_plan_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
