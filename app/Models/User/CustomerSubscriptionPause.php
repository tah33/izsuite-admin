<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer subscription's pause (Doc 20 section 20.20 - Phase E2a): from
 * the first day it is paused, why, the day it is expected to resume - the
 * schedule resumes it then; none, by hand - its billing meanwhile, and what
 * its customer may use meanwhile (its service access, kept or suspended -
 * for the business to act on), who paused it and when. Once resumed: the
 * first day it is active again, and who resumed it (none: the schedule).
 *
 * Billing stopped, a billing period that begins inside it - from its first
 * day to the day before it resumed - is never billed: it is kept as not
 * billed (CustomerSubscriptionPeriod::PAUSED) on its day, or as it resumes.
 * Billing continued, its periods are invoiced as before. Kept as it was, its
 * subscription's pause history (20.20's rule).
 *
 * Phase E2b: its term extended - nothing billed while it is paused; as it
 * resumes, its subscription's billing days move on by the days it was
 * paused. The period it was paused in (extended_*) goes on after it for the
 * days it had left, and its periods are worked out from anchor_on from then
 * (period anchor_sequence beginning on it) - its billing re-anchored, so the
 * days billed, or to be billed, are not lost (CustomerSubscriptionSchedule).
 */
class CustomerSubscriptionPause extends Model
{
    /** Its billing meanwhile: no period that begins while it is paused is billed - or invoiced as before - or (Phase E2b) its term extended by the days paused. */
    public const STOP = 'stop';

    public const CONTINUE = 'continue';

    public const EXTEND = 'extend';

    public const BILLINGS = [self::STOP, self::CONTINUE, self::EXTEND];

    /** Its service access meanwhile: kept, or suspended. */
    public const KEEP = 'keep';

    public const SUSPEND = 'suspend';

    public const ACCESS = [self::KEEP, self::SUSPEND];

    protected $fillable = [
        'customer_subscription_id',
        'paused_on',
        'resumes_on',
        'resumed_on',
        'reason',
        'billing',
        'access',
        'paused_by',
        'resumed_by',
        'resumed_at',
        'extended_sequence',
        'extended_from',
        'extended_days',
        'anchor_on',
        'anchor_sequence',
    ];

    protected $casts = [
        'paused_on'         => 'date:Y-m-d',
        'resumes_on'        => 'date:Y-m-d',
        'resumed_on'        => 'date:Y-m-d',
        'resumed_at'        => 'datetime',
        'extended_sequence' => 'integer',
        'extended_from'     => 'date:Y-m-d',
        'extended_days'     => 'integer',
        'anchor_on'         => 'date:Y-m-d',
        'anchor_sequence'   => 'integer',
    ];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(CustomerSubscription::class, 'customer_subscription_id');
    }

    public function pauser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paused_by');
    }

    public function resumer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resumed_by');
    }

    public function stopsBilling(): bool
    {
        return $this->billing === self::STOP;
    }

    /** Phase E2b: whether its term is extended by the days it is paused - nothing billed meanwhile. */
    public function extendsTerm(): bool
    {
        return $this->billing === self::EXTEND;
    }

    /** Whether a period beginning on $day begins inside it - from its first day to the day before it resumed. */
    public function covers(string $day): bool
    {
        return $this->paused_on->toDateString() <= $day && ($this->resumed_on === null || $day < $this->resumed_on->toDateString());
    }
}
