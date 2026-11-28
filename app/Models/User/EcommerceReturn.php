<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's request to return some of an online order's products (Doc 19
 * section 19.33 - Phase I1a), numbered RMA-00001: which products and how
 * many, why, what they would like done and their comments - asked from the
 * order's own page or their account's - and the business's answer: approved,
 * with instructions for sending them back, or rejected with a reason the
 * customer is shown. Approving refunds nothing by itself (19.33): refunds
 * and store credit come with Phase I2.
 */
class EcommerceReturn extends Model
{
    /** The business's sequence its numbers come from (WorkspaceSequence). */
    public const NUMBER_SEQUENCE = 'ecommerce_return';

    public const NUMBER_PREFIX = 'RMA-';

    public const REQUESTED = 'requested';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const STATUSES = [self::REQUESTED, self::APPROVED, self::REJECTED];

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
    ];

    protected $casts = [
        'storefront_id'          => 'integer',
        'ecommerce_order_id'     => 'integer',
        'storefront_customer_id' => 'integer',
        'decided_at'             => 'datetime',
        'decided_by'             => 'integer',
    ];

    /** Rejected requests hold nothing back: their products may be asked for again. */
    public function holds(): bool
    {
        return $this->status !== self::REJECTED;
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

    public function lines(): HasMany
    {
        return $this->hasMany(EcommerceReturnLine::class)->orderBy('position');
    }
}
