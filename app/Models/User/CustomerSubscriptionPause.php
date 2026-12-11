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
 */
class CustomerSubscriptionPause extends Model
{
    /** Its billing meanwhile: no period that begins while it is paused is billed - or invoiced as before. */
    public const STOP = 'stop';

    public const CONTINUE = 'continue';

    public const BILLINGS = [self::STOP, self::CONTINUE];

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
    ];

    protected $casts = [
        'paused_on'  => 'date:Y-m-d',
        'resumes_on' => 'date:Y-m-d',
        'resumed_on' => 'date:Y-m-d',
        'resumed_at' => 'datetime',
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

    /** Whether a period beginning on $day begins inside it - from its first day to the day before it resumed. */
    public function covers(string $day): bool
    {
        return $this->paused_on->toDateString() <= $day && ($this->resumed_on === null || $day < $this->resumed_on->toDateString());
    }
}
