<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A subscription's usage of one of the metrics it meters, for a day (Doc 20
 * section 20.23 - Phase F1): numbered by its subscription - its usage 1,
 * 2… - with the business's own reference and a note, where given.
 *
 * Pending: recorded by someone who may not approve usage - it counts once
 * someone who may approve it does, or is rejected (reason, closed_by).
 * Approved: it counts - recorded by someone who may approve usage, or
 * approved since; reversed (reason, closed_by) once it should not have.
 * Kept as it was recorded: never changed, nor deleted.
 *
 * Phase F2: approved usage is claimed by the billing period whose invoice
 * bills it (billed_period_id) - shown as Invoiced while that invoice stands;
 * approved again once it is voided or its draft deleted.
 */
class CustomerUsageRecord extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const REVERSED = 'reversed';

    public const STATUSES = [self::PENDING, self::APPROVED, self::REJECTED, self::REVERSED];

    /** Those that count, or may: a reference is its own among them. */
    public const COUNTING = [self::PENDING, self::APPROVED];

    /** Phase F2: as it is shown - approved, and billed on an invoice that stands. Never kept as its status. */
    public const INVOICED = 'invoiced';

    protected $fillable = [
        'customer_subscription_id',
        'number',
        'usage_metric_id',
        'used_on',
        'quantity',
        'reference',
        'note',
        'status',
        'billed_period_id',
        'reason',
        'recorded_by',
        'approved_by',
        'approved_at',
        'closed_by',
        'closed_at',
    ];

    protected $casts = [
        'number'      => 'integer',
        'used_on'     => 'date:Y-m-d',
        'quantity'    => 'decimal:3',
        'approved_at' => 'datetime',
        'closed_at'   => 'datetime',
    ];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(CustomerSubscription::class, 'customer_subscription_id');
    }

    public function metric(): BelongsTo
    {
        return $this->belongsTo(CustomerUsageMetric::class, 'usage_metric_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Who rejected or reversed it. */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    /** Phase F2: the billing period whose invoice billed it. */
    public function billedPeriod(): BelongsTo
    {
        return $this->belongsTo(CustomerSubscriptionPeriod::class, 'billed_period_id');
    }

    /** Phase F2: approved, and billed on an invoice that stands - not one voided, nor a draft deleted. */
    public function isInvoiced(): bool
    {
        return $this->isApproved() && $this->billedPeriod?->status === CustomerSubscriptionPeriod::INVOICED && $this->billedPeriod->stands();
    }

    /** Phase F2: its status as it is shown - Invoiced, once billed. */
    public function shownStatus(): string
    {
        return $this->isInvoiced() ? self::INVOICED : $this->status;
    }
}
