<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One payment of a POS order (Doc 18 section 18.16 - Phase C2): its method,
 * named as it was then, the account its money goes into, the customer
 * payment it is, what it paid, what was handed over, the change and its
 * reference.
 *
 * By a method that waits to be confirmed (Phase D2) it is pending - no
 * customer payment yet, nothing in its account - until someone who may
 * confirms it, and it becomes one; or declines it, saying why, and the
 * invoice still owes it. While its sale waits (section 18.10) none of its
 * payments is a customer payment yet: each becomes one as the sale is
 * completed - or, taken already, is given back as it is cancelled.
 */
class PosOrderPayment extends Model
{
    public const COMPLETED = 'completed';

    public const PENDING = 'pending';

    public const DECLINED = 'declined';

    public const RETURNED = 'returned';

    protected $fillable = [
        // Section 18.10: the session it was taken in.
        'pos_session_id',
        'pos_payment_method_id',
        'method_name',
        'method_type',
        'payment_account_id',
        'sales_payment_id',
        'amount',
        'tendered',
        'change_given',
        'reference',
        // Phase D2: pending until confirmed - or declined, and why.
        'status',
        'closed_by',
        'closed_at',
        'decline_reason',
        // Section 18.10: given back as its sale was cancelled - cash, from this session's drawer.
        'returned_session_id',
    ];

    protected $casts = [
        'pos_session_id'        => 'integer',
        'returned_session_id'   => 'integer',
        'pos_payment_method_id' => 'integer',
        'payment_account_id'    => 'integer',
        'sales_payment_id'      => 'integer',
        'amount'                => 'decimal:2',
        'tendered'              => 'decimal:2',
        'change_given'          => 'decimal:2',
        'closed_by'             => 'integer',
        'closed_at'             => 'datetime',
    ];

    protected $attributes = [
        'status' => self::COMPLETED,
    ];

    /** Said as it is confirmed, never kept: whether that completed its sale (section 18.10). */
    public bool $completedSale = false;

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class, 'pos_order_id');
    }

    /** The session it was taken in. */
    public function session(): BelongsTo
    {
        return $this->belongsTo(PosSession::class, 'pos_session_id');
    }

    public function method(): BelongsTo
    {
        return $this->belongsTo(PosPaymentMethod::class, 'pos_payment_method_id');
    }

    public function salesPayment(): BelongsTo
    {
        return $this->belongsTo(SalesPayment::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class, 'payment_account_id');
    }
}
