<?php

namespace App\Models\Billing;

use App\Models\User\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A business's subscription to a paid plan (Doc 13 sections 11 and 12): the
 * plan, monthly or yearly, and where it stands - on a trial, awaiting its
 * first payment, or active for a paid period. One per business, reused when
 * it subscribes again; its trial, once used, stays recorded - and so does
 * the plan it last left, until it is on a new one: which, the day, and how.
 *
 * A business without one is on Billing Starter - or on a plan izSuite set it
 * up with in the admin.
 */
class WorkspaceSubscription extends Model
{
    public const MONTHLY          = 'monthly';

    public const YEARLY           = 'yearly';

    public const CYCLES           = [self::MONTHLY, self::YEARLY];

    public const TRIALING         = 'trialing';

    public const AWAITING_PAYMENT = 'awaiting_payment';

    public const ACTIVE           = 'active';

    /** Its paid period ended unpaid: the plan stays until grace_ends_on (Doc 13 Phase C2). */
    public const GRACE            = 'grace';

    public const CANCELLED        = 'cancelled';

    /** The statuses of a subscription the business is in - another cannot be started. */
    public const CURRENT          = [self::TRIALING, self::AWAITING_PAYMENT, self::ACTIVE, self::GRACE];

    /** The statuses the daily cycle moves on (SubscriptionCycle). */
    public const RUNNING          = [self::TRIALING, self::ACTIVE, self::GRACE];

    /** Shown while on a lower plan for its first period there, and - ended as it was not paid for - until it subscribes again (Doc 13 section 12). */
    public const DOWNGRADED       = 'downgraded';

    public const SUSPENDED        = 'suspended';

    /** How a plan came to its end (SubscriptionCycle::end): asked for, its trial or its renewal not paid for - in its grace, or without any. */
    public const LEFT_CANCELLED   = 'cancelled';

    public const LEFT_TRIAL       = 'trial';

    public const LEFT_GRACE       = 'grace';

    public const LEFT_ENDED       = 'ended';

    /** The two a plan paid for before ends by, unpaid. */
    public const LEFT_UNPAID      = [self::LEFT_GRACE, self::LEFT_ENDED];

    /** What a new plan clears: how the last one was left. */
    public const NOTHING_LEFT     = ['left_package_id' => null, 'left_on' => null, 'left_as' => null];

    protected $fillable           = [
        'package_id',
        'cycle',
        'status',
        // The day it began - its trial, or its first paid period (Doc 15 section 15.13).
        'started_on',
        'trial_starts_on',
        'trial_ends_on',
        'period_starts_on',
        'period_ends_on',
        'grace_ends_on',
        'cancels_at_period_end',
        'scheduled_package_id',
        'scheduled_cycle',
        // Who and what its owner chose to go as it moves to that plan, or to Billing Starter (Doc 12 section 25).
        'off_at_move',
        'last_notice_on',
        // What its plan costs it (Doc 15 Phase C3a), kept for its renewals - and a new price izSuite applied, from its day.
        'currency',
        'price',
        'next_price',
        'next_price_from',
        // The plan it last left, the business's day, and how: moved down (DOWNGRADED), or ended (LEFT_...).
        'left_package_id',
        'left_on',
        'left_as',
    ];

    protected $casts              = [
        'price'                 => 'decimal:2',
        'next_price'            => 'decimal:2',
        'next_price_from'       => 'date',
        'started_on'            => 'date',
        'left_on'               => 'date',
        'trial_starts_on'       => 'date',
        'trial_ends_on'         => 'date',
        'period_starts_on'      => 'date',
        'period_ends_on'        => 'date',
        'grace_ends_on'         => 'date',
        'cancels_at_period_end' => 'boolean',
        'off_at_move'           => 'array',
        'last_notice_on'        => 'date',
    ];

    /** The currency it pays in (Doc 15 Phase C3a): its own, once priced - else its plan's main one. */
    public function paysIn(): string
    {
        return (string) ($this->currency ?: $this->package?->price_currency ?: 'USD');
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /** The lower plan - or the same one, monthly - it moves to as its paid period ends (Phase C2b). */
    public function scheduledPackage(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'scheduled_package_id');
    }

    /** The plan it last left: the higher one it moved down from, or the one that ended. */
    public function leftPackage(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'left_package_id');
    }

    public function isCurrent(): bool
    {
        return in_array($this->status, self::CURRENT, true);
    }

    /** On the lower plan it moved down to, in its first period there. */
    public function isDowngraded(): bool
    {
        return $this->status === self::ACTIVE && $this->left_as === self::DOWNGRADED;
    }

    /**
     * How the business stands after a plan that ended: Suspended, its apps
     * off as the plan was not paid for, or Cancelled - as asked, or its trial
     * not carried on with. Null while it has a subscription, and for one that
     * never started, or ended before that was recorded.
     */
    public function endedAs(): ?string
    {
        return match (true) {
            $this->isCurrent() || ! $this->left_on || $this->left_as === self::DOWNGRADED => null,
            in_array($this->left_as, self::LEFT_UNPAID, true)                               => self::SUSPENDED,
            default                                                                         => self::CANCELLED,
        };
    }
}
