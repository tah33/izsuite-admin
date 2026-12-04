<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Settings → Customer Subscriptions (Doc 20 section 20.33 - Phases A1, B1
 * and C1): the prefix of the subscriptions' numbers (SUB-00001), what a new
 * plan starts with - its billing interval and timing - how a new
 * subscription's invoices are made, and what a missed period's invoice is
 * made as (the catch-up rule, 20.12). Settings never saved read as these
 * defaults.
 */
class CustomerSubscriptionSetting extends Model
{
    /** A missed period's invoice made as its subscription says. */
    public const MISSED_AS_SET = 'as_set';

    /** A missed period's invoice made as a draft for review, whatever its subscription says. */
    public const MISSED_DRAFT = 'draft';

    public const MISSED_RULES = [self::MISSED_AS_SET, self::MISSED_DRAFT];

    protected $fillable = [
        'subscription_prefix',
        'default_interval_count',
        'default_interval_unit',
        'default_timing',
        'default_invoice_method',
        'missed_invoices',
    ];

    protected $attributes = [
        'subscription_prefix'    => 'SUB-',
        'default_interval_count' => 1,
        'default_interval_unit'  => CustomerPlan::UNIT_MONTH,
        'default_timing'         => CustomerPlan::IN_ADVANCE,
        'default_invoice_method' => CustomerSubscription::INVOICE_DRAFT,
        'missed_invoices'        => self::MISSED_AS_SET,
    ];

    protected $casts = [
        'default_interval_count' => 'integer',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
