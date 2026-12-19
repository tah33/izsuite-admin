<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A refund of an online order (Doc 19 section 19.33 - Phase I2a): from one of
 * its received returns, or from the order itself. Underneath, a credit note of
 * the order's invoice, issued at once, and - where money went back - a
 * customer refund out of the account the order's payment went into. It keeps
 * what was credited, paid back and kept as the customer's credit, by which
 * method - and (Phase I2b) why, when another of the store's - why and by
 * whom. Never deleted: a mistake is reversed in Sales. Phase J2c: one that
 * paid something back is numbered, RF-00001 - its refund receipt's number.
 */
class EcommerceRefund extends Model
{
    /** Phase J2c: its refund receipt's number, by the business's own sequence. */
    public const NUMBER_PREFIX = 'RF-';

    public const NUMBER_SEQUENCE = 'ecommerce_refund';

    protected $fillable = [
        'ecommerce_order_id',
        'ecommerce_return_id',
        // Phase J2c.
        'number',
        'credit_note_id',
        'sales_payment_id',
        'payment_account_id',
        'currency',
        'total',
        'refunded',
        // Doc 21 Phase H2e: what went back to the gift cards that paid the order, and to which.
        'gift_card_refunded',
        'gift_cards',
        'kept',
        'method_name',
        'method_type',
        // Phase I2b: why it went back by another of the store's methods.
        'method_reason',
        'reason',
        'created_by',
    ];

    protected $casts = [
        'workspace_id'        => 'integer',
        'ecommerce_order_id'  => 'integer',
        'ecommerce_return_id' => 'integer',
        'credit_note_id'      => 'integer',
        'sales_payment_id'    => 'integer',
        'payment_account_id'  => 'integer',
        'total'               => 'decimal:2',
        'refunded'            => 'decimal:2',
        'gift_card_refunded'  => 'decimal:2',
        'gift_cards'          => 'array',
        'kept'                => 'decimal:2',
        'created_by'          => 'integer',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(EcommerceOrder::class, 'ecommerce_order_id');
    }

    public function return(): BelongsTo
    {
        return $this->belongsTo(EcommerceReturn::class, 'ecommerce_return_id');
    }

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class, 'credit_note_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SalesPayment::class, 'sales_payment_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
