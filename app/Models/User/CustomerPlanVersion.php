<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A version of a subscription plan (Doc 20 section 20.5 - Phase A1): its
 * terms and lines as they were - the first when the plan was first made
 * active, another with each change after. A subscription keeps the version
 * it was activated on (Phase B), so a later change rewrites no subscription
 * or invoice (20.39).
 *
 * Its snapshot: code, name, description, currency, interval_count,
 * interval_unit, timing, payment_terms, notes, billing_model, amount and
 * lines - each item_id, item, description, billing_model, quantity,
 * unit_price and amount.
 */
class CustomerPlanVersion extends Model
{
    protected $fillable = [
        'version',
        'snapshot',
        'created_by',
    ];

    protected $casts = [
        'version'  => 'integer',
        'snapshot' => 'array',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(CustomerPlan::class, 'customer_plan_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
