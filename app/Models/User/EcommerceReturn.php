<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A customer's request to return some of an online order's products (Doc 19
 * section 19.33 - Phase I1a), numbered RMA-00001: which products and how
 * many, why, what they would like done and their comments - asked from the
 * order's own page or their account's - and the business's answer: approved,
 * with instructions for sending them back, or rejected with a reason the
 * customer is shown. Approving refunds nothing by itself (19.33): refunds
 * and store credit come with Phase I2. From Phase I1b it is received - the
 * day it came, each product's condition and a note for the business - or
 * cancelled: by the business, with why, or withdrawn by its customer. A
 * received one is completed (Phases I2a and I3) by its refund, or by its
 * products sent to the customer again - a replacement - or back repaired, at
 * no charge, on a day, with its carrier and tracking.
 */
class EcommerceReturn extends Model
{
    /** The business's sequence its numbers come from (WorkspaceSequence). */
    public const NUMBER_SEQUENCE = 'ecommerce_return';

    public const NUMBER_PREFIX = 'RMA-';

    public const REQUESTED = 'requested';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /** Phase I1b: what was sent back came, or the request was called off. */
    public const RECEIVED = 'received';

    public const CANCELLED = 'cancelled';

    /** Phase I2a: a received return refunded - its refund on it; (Phase I3) or its products sent again, or back repaired (completed_as). */
    public const COMPLETED = 'completed';

    public const STATUSES = [self::REQUESTED, self::APPROVED, self::REJECTED, self::RECEIVED, self::CANCELLED, self::COMPLETED];

    /** Phase I1b: each product as it came back - or did not. Stock follows them with Inventory (19.25). */
    public const CONDITIONS = ['resellable', 'damaged', 'defective', 'not_returned'];

    public const NOT_RETURNED = 'not_returned';

    /** Why the customer sends them back, each in their words. */
    public const REASON_WORDS = [
        'damaged'          => 'Damaged',
        'defective'        => 'Defective',
        'wrong_item'       => 'Wrong item sent',
        'not_as_described' => 'Not as described',
        'unwanted'         => 'No longer needed',
        'other'            => 'Other',
    ];

    public const REASONS = ['damaged', 'defective', 'wrong_item', 'not_as_described', 'unwanted', 'other'];

    /** What the customer would like done (19.33's resolutions but rejection), each in their words. */
    public const RESOLUTION_WORDS = [
        'refund'      => 'A refund',
        'replacement' => 'A replacement',
        'credit'      => 'Store credit',
        'repair'      => 'A repair',
    ];

    public const RESOLUTIONS = ['refund', 'replacement', 'credit', 'repair'];

    /** Phase I3: how a received return was completed - refunded (Phase I2a), or its products sent again or back repaired. */
    public const BY_REFUND = 'refund';

    public const BY_REPLACEMENT = 'replacement';

    public const BY_REPAIR = 'repair';

    /** Phase I3: the ways a received return is completed by sending its products to the customer, at no charge. */
    public const SENT_AS = [self::BY_REPLACEMENT, self::BY_REPAIR];

    /** How long a customer's comments and the business's instructions or reason may be. */
    public const MAX_TEXT = 2000;

    protected $fillable = [
        'storefront_id',
        'ecommerce_order_id',
        'storefront_customer_id',
        'number',
        'status',
        'reason',
        'resolution',
        'comments',
        'instructions',
        'rejection_reason',
        'decided_at',
        'decided_by',
        // Phase I1b: received - the day it came, the business's note, and when and by whom it was recorded.
        'received_on',
        'received_note',
        'received_at',
        'received_by',
        // Phase I1b: cancelled - why, when and by whom; none of the three but when, when its customer withdrew it.
        'cancel_reason',
        'cancelled_at',
        'cancelled_by',
        // Phase I3: how it was completed, and - sent again or back repaired - the day, its carrier and tracking, and by whom.
        'completed_as',
        'sent_on',
        'carrier',
        'tracking_number',
        'tracking_url',
        'sent_at',
        'sent_by',
    ];

    protected $casts = [
        'storefront_id'          => 'integer',
        'ecommerce_order_id'     => 'integer',
        'storefront_customer_id' => 'integer',
        'decided_at'             => 'datetime',
        'decided_by'             => 'integer',
        'received_on'            => 'date:Y-m-d',
        'received_at'            => 'datetime',
        'received_by'            => 'integer',
        'cancelled_at'           => 'datetime',
        'cancelled_by'           => 'integer',
        'sent_on'                => 'date:Y-m-d',
        'sent_at'                => 'datetime',
        'sent_by'                => 'integer',
    ];

    /** Rejected and cancelled requests hold nothing back: their products may be asked for again. */
    public function holds(): bool
    {
        return ! in_array($this->status, [self::REJECTED, self::CANCELLED], true);
    }

    /** Phase I1b: cancelled by its customer, not by the business. */
    public function withdrawn(): bool
    {
        return $this->status === self::CANCELLED && $this->cancelled_by === null && $this->cancel_reason === null;
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function storefront(): BelongsTo
    {
        return $this->belongsTo(Storefront::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(EcommerceOrder::class, 'ecommerce_order_id');
    }

    /** The store account it was asked from, if the customer was signed in. */
    public function customerAccount(): BelongsTo
    {
        return $this->belongsTo(StorefrontCustomer::class, 'storefront_customer_id');
    }

    /** Who approved or rejected it. */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** Phase I1b: who recorded it received. */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** Phase I1b: who cancelled it - none when its customer withdrew it. */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** Phase I3: who recorded its replacement or repair sent. */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** Phase I2a: its refund, once a received return is refunded. */
    public function refund(): HasOne
    {
        return $this->hasOne(EcommerceRefund::class, 'ecommerce_return_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(EcommerceReturnLine::class)->orderBy('position');
    }
}
