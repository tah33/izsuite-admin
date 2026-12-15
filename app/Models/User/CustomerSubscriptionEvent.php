<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A step in a customer subscription's history (Doc 20 Phase D1): activated,
 * its trial started, made active from its trial (converted), expired as its
 * trial ended, or cancelled - from which status to which, the business's day
 * it took effect, a note of how, and who did it (none: the schedule). Kept
 * as it happened: the trial conversion history 20.15 asks for, and the base
 * for later phases' plan changes, pauses and cancellations.
 */
class CustomerSubscriptionEvent extends Model
{
    public const ACTIVATED = 'activated';

    public const TRIAL_STARTED = 'trial_started';

    public const CONVERTED = 'converted';

    public const EXPIRED = 'expired';

    public const CANCELLED = 'cancelled';

    /** Phase E1: its cancellation scheduled - at the end of its billing period, or on a day chosen - or withdrawn. */
    public const CANCELLATION_SCHEDULED = 'cancellation_scheduled';

    public const CANCELLATION_WITHDRAWN = 'cancellation_withdrawn';

    /** Phase E2a: paused, and resumed. */
    public const PAUSED = 'paused';

    public const RESUMED = 'resumed';

    /** Phase E3a: moved to another plan (20.18) - its note says from which to which, and why. */
    public const PLAN_CHANGED = 'plan_changed';

    /** Phase E4a: moved to its plan's current version's prices (20.19). */
    public const PRICE_CHANGED = 'price_changed';

    /** Phase E4b: a new term begun as one ended (20.21) - its note says which, and how it was renewed. */
    public const RENEWED = 'renewed';

    /** Phase E4b: its next term confirmed by hand - renewed as its term ends - that confirmation withdrawn, and its renewal changed. */
    public const RENEWAL_CONFIRMED = 'renewal_confirmed';

    public const RENEWAL_WITHDRAWN = 'renewal_withdrawn';

    public const RENEWAL_CHANGED = 'renewal_changed';

    /** Phase G2a: Past Due - an invoice of it overdue. */
    public const PAST_DUE = 'past_due';

    /** Phase G2a: no longer Past Due - none of its invoices overdue. */
    public const PAID_UP = 'paid_up';

    /** Phase G2b: suspended by the schedule - Past Due so many days. */
    public const SUSPENDED = 'suspended';

    /** Phase G2b: reinstated - none of its invoices overdue, its suspension ended. */
    public const REINSTATED = 'reinstated';

    /** Phase G3a: a payment its customer reported through its invoice's link, marked not received - a failed payment (20.26). */
    public const PAYMENT_FAILED = 'payment_failed';

    protected $fillable = [
        'customer_subscription_id',
        'event',
        'from_status',
        'to_status',
        'effective_on',
        'note',
        'user_id',
        'by_customer',
    ];

    protected $casts = [
        'effective_on' => 'date:Y-m-d',
        'by_customer'  => 'boolean',
    ];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(CustomerSubscription::class, 'customer_subscription_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
