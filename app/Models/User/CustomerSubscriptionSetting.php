<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Settings → Customer Subscriptions (Doc 20 section 20.33 - Phase A1): the
 * prefix of the subscriptions' numbers (SUB-00001), and what a new plan
 * starts with - its billing interval and timing. Settings never saved read
 * as these defaults.
 */
class CustomerSubscriptionSetting extends Model
{
    protected $fillable = [
        'subscription_prefix',
        'default_interval_count',
        'default_interval_unit',
        'default_timing',
    ];

    protected $attributes = [
        'subscription_prefix'    => 'SUB-',
        'default_interval_count' => 1,
        'default_interval_unit'  => CustomerPlan::UNIT_MONTH,
        'default_timing'         => CustomerPlan::IN_ADVANCE,
    ];

    protected $casts = [
        'default_interval_count' => 'integer',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
