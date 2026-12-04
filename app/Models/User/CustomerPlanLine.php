<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line of a subscription plan, or one of its add-ons (Doc 20 sections 20.7
 * and 20.8 - Phases A1 and A2): a product or service, with its own words when
 * the item's name is not enough, and its billing model:
 *
 * - Fixed Price: a price for its quantity, each period;
 * - Per-Unit Quantity: a price per unit of the subscription's quantity, which
 *   starts at its quantity;
 * - Graduated or Volume: that quantity priced by its tiers - each up to a
 *   quantity, the last for everything above, with a price per unit and a
 *   flat fee. Graduated prices each portion by its own tier; Volume prices
 *   every unit by the tier the whole quantity falls in;
 * - Metered Usage: the usage of its metric recorded in the period (Phase F),
 *   over the usage it includes, at its price per unit - always in arrears;
 * - One-time, for an add-on only: a price for its quantity, charged once.
 *
 * Whether a subscription's discount applies to it is its own (discountable).
 * Its tax is its item's.
 */
class CustomerPlanLine extends Model
{
    /** A plan line's billing models (20.7). */
    public const MODELS = [CustomerPlan::FIXED, CustomerPlan::PER_UNIT, CustomerPlan::GRADUATED, CustomerPlan::VOLUME, CustomerPlan::METERED];

    /** An add-on's: a plan line's, or charged once (20.8). */
    public const ADDON_MODELS = [...self::MODELS, CustomerPlan::ONE_TIME];

    /** Priced by tiers. */
    public const TIERED = [CustomerPlan::GRADUATED, CustomerPlan::VOLUME];

    /** The most tiers a line has. */
    public const MAX_TIERS = 10;

    protected $fillable = [
        'is_addon',
        'item_id',
        'description',
        'billing_model',
        'usage_metric_id',
        'quantity',
        'included_quantity',
        'unit_price',
        'tiers',
        'discountable',
        'position',
    ];

    protected $attributes = [
        'is_addon'      => false,
        'billing_model' => CustomerPlan::FIXED,
        'quantity'      => '1.000',
        'discountable'  => true,
        'position'      => 1,
    ];

    protected $casts = [
        'is_addon'          => 'boolean',
        'quantity'          => 'decimal:3',
        'included_quantity' => 'decimal:3',
        'unit_price'        => 'decimal:2',
        'tiers'             => 'array',
        'discountable'      => 'boolean',
        'position'          => 'integer',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(CustomerPlan::class, 'customer_plan_id');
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
