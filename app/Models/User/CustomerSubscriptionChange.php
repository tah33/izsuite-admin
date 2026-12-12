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
 *
 * Phase E3a (20.18): a plan change, a change of its own kind - the plan and
 * version it left and took (from_plan_*, to_plan_*), whether it bills more or
 * less each period (direction), the customer's confirmation and why. Its
 * lines let go of every line of the plan it left and take the new plan's;
 * made today, on a day chosen (date) or at its next renewal; prorated as its
 * subscription's policy was - the old plan's unused days credited, the new
 * plan's days charged - its adjustments saying so. On a day, the schedule
 * makes it as that day begins; what it could not credit or charge then is
 * said in billing_note.
 *
 * Phase E3b: how it found its subscription billed and left it (from_ and
 * to_ interval_count, interval_unit and timing). One billed otherwise begins
 * its billing again from the day it takes effect: once a period has been
 * invoiced, that re-anchoring is kept on it as it is made - anchor_on, and
 * anchor_sequence, the period beginning that day - and its periods follow
 * one another from it (CustomerSubscriptionSchedule).
 */
class CustomerSubscriptionChange extends Model
{
    /** Phase E3a: what a change changes - its quantities and add-ons (Phase D2b), or its plan. */
    public const KIND_QUANTITY = 'quantity';

    public const KIND_PLAN = 'plan';

    /** Phase E3a: a plan change billing more each period, less, or the same. */
    public const UPGRADE = 'upgrade';

    public const DOWNGRADE = 'downgrade';

    public const SAME = 'same';

    public const SCHEDULED = 'scheduled';

    public const APPLIED = 'applied';

    public const CANCELLED = 'cancelled';

    /** Taking effect today, or as its next billing period starts. */
    public const NOW = 'now';

    public const RENEWAL = 'renewal';

    /** Phase E3a: a plan change on a day chosen. */
    public const DATE = 'date';

    /** An adjustment: more for the rest of the period, less, or a one-time add-on's charge in full. */
    public const CHARGE = 'charge';

    public const CREDIT = 'credit';

    public const ONCE = 'once';

    protected $fillable = [
        'customer_subscription_id',
        'number',
        'kind',
        'status',
        'effective',
        'effective_on',
        'proration',
        'from_plan_id',
        'from_plan_version',
        'to_plan_id',
        'to_plan_version',
        'direction',
        'from_amount',
        'to_amount',
        'from_interval_count',
        'from_interval_unit',
        'from_timing',
        'to_interval_count',
        'to_interval_unit',
        'to_timing',
        'anchor_on',
        'anchor_sequence',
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
        'confirmed',
        'confirmation',
        'billing_note',
        'made_by',
        'applied_at',
        'cancelled_at',
        'cancelled_by',
    ];

    protected $attributes = [
        'kind'          => self::KIND_QUANTITY,
        'charge_amount' => '0.00',
        'credit_amount' => '0.00',
        'confirmed'     => false,
    ];

    protected $casts = [
        'number'           => 'integer',
        'from_plan_version' => 'integer',
        'to_plan_version'  => 'integer',
        'from_amount'      => 'decimal:2',
        'to_amount'        => 'decimal:2',
        'from_interval_count' => 'integer',
        'to_interval_count' => 'integer',
        'anchor_on'        => 'date:Y-m-d',
        'anchor_sequence'  => 'integer',
        'confirmed'        => 'boolean',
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

    /** Phase E3a: the plan it left, and the plan it took. */
    public function fromPlan(): BelongsTo
    {
        return $this->belongsTo(CustomerPlan::class, 'from_plan_id');
    }

    public function toPlan(): BelongsTo
    {
        return $this->belongsTo(CustomerPlan::class, 'to_plan_id');
    }

    public function isScheduled(): bool
    {
        return $this->status === self::SCHEDULED;
    }

    /** Phase E3a: whether it moves its subscription to another plan. */
    public function isPlanChange(): bool
    {
        return $this->kind === self::KIND_PLAN;
    }

    /** Phase E3b: whether it moves its subscription to a plan billed at another interval or timing - its billing begun again. */
    public function billedOtherwise(): bool
    {
        return $this->isPlanChange() && $this->to_interval_unit !== null && (
            $this->to_interval_count !== $this->from_interval_count || $this->to_interval_unit !== $this->from_interval_unit || $this->to_timing !== $this->from_timing
        );
    }

    /** Phase E3b: how it found its subscription billed ($side from) or left it (to) - none on a change made before Phase E3b. @return ?array{interval_count: int, interval_unit: string, timing: string} */
    public function billing(string $side): ?array
    {
        $unit = $side === 'from' ? $this->from_interval_unit : $this->to_interval_unit;

        if ($unit === null) {
            return null;
        }

        return $side === 'from'
            ? ['interval_count' => (int) $this->from_interval_count, 'interval_unit' => $unit, 'timing' => (string) $this->from_timing]
            : ['interval_count' => (int) $this->to_interval_count, 'interval_unit' => $unit, 'timing' => (string) $this->to_timing];
    }

    /** Its adjustments of $kind. */
    public function adjustmentsOf(string ...$kinds): array
    {
        return array_values(array_filter($this->adjustments ?? [], fn (array $row) => in_array($row['kind'], $kinds, true)));
    }
}
