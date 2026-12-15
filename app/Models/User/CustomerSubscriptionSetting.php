<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Settings → Customer Subscriptions (Doc 20 section 20.33 - Phases A1, B1,
 * C1, C2, D1 and D2a): the prefix of the subscriptions' numbers (SUB-00001),
 * what a new plan starts with - its billing interval and timing, and its
 * proration policy (20.17) - how a new
 * subscription's invoices are made, what a missed period's invoice is made as
 * (the catch-up rule, 20.12), whether a customer's subscriptions billed the
 * same day share one invoice (20.14), and how many days before a trial ends
 * its customer is told so (20.15; 0: not told). Phase E3a: whether a plan
 * change needs the customer's confirmation (20.18). Phase E4a: how many days
 * ahead its customer is told of a price change at least (20.19), which takes
 * effect no sooner. Phase E4b: how many days before a renewal its customer
 * is reminded (20.21; 0: not reminded), and whether a renewal by hand needs
 * the customer's confirmation. Phase G2a: the days after an invoice's due
 * day its customer is reminded while it is unpaid (20.27; none: not
 * reminded). Phase G2b: the days after an invoice's due day, unpaid, a
 * subscription Past Due is suspended, and cancelled (20.27; none: never, as
 * both are at first). Settings never saved read as these defaults.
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
        'consolidate_invoices',
        'trial_notice_days',
        'default_proration',
        'plan_change_confirmation',
        'price_change_notice_days',
        'renewal_notice_days',
        'renewal_confirmation',
        'reminder_days',
        'suspend_after_days',
        'cancel_after_days',
        'portal_price_answers',
        'portal_renewals',
        'portal_cancellations',
    ];

    protected $attributes = [
        'subscription_prefix'    => 'SUB-',
        'default_interval_count' => 1,
        'default_interval_unit'  => CustomerPlan::UNIT_MONTH,
        'default_timing'         => CustomerPlan::IN_ADVANCE,
        'default_invoice_method' => CustomerSubscription::INVOICE_DRAFT,
        'missed_invoices'        => self::MISSED_AS_SET,
        'consolidate_invoices'   => false,
        'trial_notice_days'      => 3,
        'default_proration'      => CustomerPlan::PRORATE_NEXT_INVOICE,
        'plan_change_confirmation' => false,
        'price_change_notice_days' => 30,
        'renewal_notice_days'      => 30,
        'renewal_confirmation'     => false,
        'reminder_days'            => '1,7,14',
        'suspend_after_days'       => null,
        'cancel_after_days'        => null,
        'portal_price_answers'     => true,
        'portal_renewals'          => true,
        'portal_cancellations'     => false,
    ];

    protected $casts = [
        'default_interval_count' => 'integer',
        'consolidate_invoices'   => 'boolean',
        'plan_change_confirmation' => 'boolean',
        'trial_notice_days'      => 'integer',
        'price_change_notice_days' => 'integer',
        'renewal_notice_days'      => 'integer',
        'renewal_confirmation'     => 'boolean',
        'suspend_after_days'       => 'integer',
        'cancel_after_days'        => 'integer',
        'portal_price_answers'     => 'boolean',
        'portal_renewals'          => 'boolean',
        'portal_cancellations'     => 'boolean',
    ];

    /** Phase G2a: the days after an invoice's due day its customer is reminded, in order - none: not reminded. */
    public function reminderDays(): array
    {
        return collect(explode(',', (string) $this->reminder_days))
            ->map(fn (string $day) => trim($day))
            ->filter(fn (string $day) => ctype_digit($day) && (int) $day > 0)
            ->map(fn (string $day) => (int) $day)
            ->unique()->sort()->values()->all();
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
