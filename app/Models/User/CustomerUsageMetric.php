<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A usage metric of Settings → Customer Subscriptions (Doc 20 sections 20.23
 * and 20.33 - Phase A2): something measured for a plan's metered lines - API
 * calls, storage - with a code unique in the business, in capitals, a name
 * and its unit (call, GB). An inactive metric is put on no new line. One a
 * plan line has is made inactive, never deleted.
 */
class CustomerUsageMetric extends Model
{
    protected $fillable = [
        'code',
        'name',
        'unit',
        'is_active',
    ];

    protected $attributes = [
        'is_active' => true,
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** The plan lines and add-ons metered by it. */
    public function planLines(): HasMany
    {
        return $this->hasMany(CustomerPlanLine::class, 'usage_metric_id');
    }

    /** The subscriptions' lines and add-ons metered by it (Doc 20 Phase B1), kept after their plan has moved on. */
    public function subscriptionLines(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionLine::class, 'usage_metric_id');
    }

    /** Phase F1: the usage recorded of it - kept, so it is never deleted. */
    public function usageRecords(): HasMany
    {
        return $this->hasMany(CustomerUsageRecord::class, 'usage_metric_id');
    }
}
