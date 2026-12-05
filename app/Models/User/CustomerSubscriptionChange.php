<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change of an active subscription's quantities and add-ons (Doc 20
 * section 20.17 - Phase D2b), numbered per subscription: made today, or
 * scheduled for its next renewal - applied as that period starts, or
 * cancelled until then.
 *
 * lines: what it changed - each line's quantity from and to, an add-on taken
 * (from none) or let go (to none). A change made today in a period already
 * invoiced is prorated as its subscription's policy was: its days of that
 * period (days, of_days) and adjustments - each line's charge or credit,
 * before tax - charged on an invoice of their own at once, or on its next
 * invoice (billed_period_id: the period whose invoice billed them), credited
 * on a credit note of the period's invoice at once (credit_note_id).
 */
class CustomerSubscriptionChange extends Model
{
    public const SCHEDULED = 'scheduled';

    public const APPLIED = 'applied';

    public const CANCELLED = 'cancelled';

    /** Taking effect today, or as its next billing period starts. */
    public const NOW = 'now';

    public const RENEWAL = 'renewal';

    /** An adjustment: more for the rest of the period, less, or a one-time add-on's charge in full. */
    public const CHARGE = 'charge';

    public const CREDIT = 'credit';

    public const ONCE = 'once';

    protected $fillable = [
        'customer_subscription_id',
        'number',
        'status',
        'effective',
        'effective_on',
        'proration',
        'lines',
        'period_starts_on',
        'period_ends_on',
        'days',
        'of_days',
        'adjustments',
        'charge_amount',
        'credit_amount',
        'billed_period_id',
        'credit_note_id',
        'note',
        'made_by',
        'applied_at',
        'cancelled_at',
        'cancelled_by',
    ];

    protected $attributes = [
        'charge_amount' => '0.00',
        'credit_amount' => '0.00',
    ];

    protected $casts = [
        'number'           => 'integer',
        'effective_on'     => 'date:Y-m-d',
        'lines'            => 'array',
        'period_starts_on' => 'date:Y-m-d',
        'period_ends_on'   => 'date:Y-m-d',
        'days'             => 'integer',
        'of_days'          => 'integer',
        'adjustments'      => 'array',
        'charge_amount'    => 'decimal:2',
        'credit_amount'    => 'decimal:2',
        'applied_at'       => 'datetime',
        'cancelled_at'     => 'datetime',
    ];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(CustomerSubscription::class, 'customer_subscription_id');
    }

    public function billedPeriod(): BelongsTo
    {
        return $this->belongsTo(CustomerSubscriptionPeriod::class, 'billed_period_id');
    }

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class, 'credit_note_id');
    }

    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'made_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isScheduled(): bool
    {
        return $this->status === self::SCHEDULED;
    }

    /** Its adjustments of $kind. */
    public function adjustmentsOf(string ...$kinds): array
    {
        return array_values(array_filter($this->adjustments ?? [], fn (array $row) => in_array($row['kind'], $kinds, true)));
    }
}
