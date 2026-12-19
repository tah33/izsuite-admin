<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One e-mail of an online order to its customer (Doc 19 section 19.35 -
 * Phase D5), kept with the order as its history: its kind, to whom, and
 * whether it went - queued, sent, or failed after its tries, with why. From
 * Phase I5 one the business stopped sending is not kept, and those sent are
 * listed in the customer's account too.
 */
class EcommerceOrderEmail extends Model
{
    public const ORDER_RECEIVED = 'order_received';

    /** Phase F2: the order confirmed, with its invoice's link. */
    public const ORDER_CONFIRMED = 'order_confirmed';

    /** Phase F3: a payment recorded, or marked failed - with the invoice's link, once there is an invoice. */
    public const PAYMENT_RECEIVED = 'payment_received';

    public const PAYMENT_FAILED = 'payment_failed';

    /** Phase F4: the order cancelled - never why. */
    public const ORDER_CANCELLED = 'order_cancelled';

    /** Phase F6a: a payment link - what it asks, until when, and its page. */
    public const PAYMENT_LINK = 'payment_link';

    /** Phase G1: a shipment on its way, with its tracking; the order ready to collect; a shipment delivered, or the order collected. */
    public const ORDER_SHIPPED = 'order_shipped';

    public const ORDER_READY = 'order_ready';

    public const ORDER_DELIVERED = 'order_delivered';

    /** Phase G3a: digital products delivered - their keys, links or note - and a service performed. */
    public const DIGITAL_DELIVERED = 'digital_delivered';

    public const SERVICE_PERFORMED = 'service_performed';

    /** Phase I1a: a return request received, approved or rejected - its return's number in the job's details (StoreReturnMailer). */
    public const RETURN_REQUESTED = 'return_requested';

    public const RETURN_APPROVED = 'return_approved';

    public const RETURN_REJECTED = 'return_rejected';

    /** Phase I1b: what was sent back came; the return cancelled by the business, or withdrawn by its customer. */
    public const RETURN_RECEIVED = 'return_received';

    public const RETURN_CANCELLED = 'return_cancelled';

    /** Phase I3: a received return's products sent again, or back repaired. */
    public const RETURN_REPLACED = 'return_replaced';

    public const RETURN_REPAIRED = 'return_repaired';

    public const RETURN_KINDS = [self::RETURN_REQUESTED, self::RETURN_APPROVED, self::RETURN_REJECTED, self::RETURN_RECEIVED, self::RETURN_CANCELLED, self::RETURN_REPLACED, self::RETURN_REPAIRED];

    /** Phase I2a: a refund made - its refund in the job's details (StoreRefundMailer). */
    public const REFUND_COMPLETED = 'refund_completed';

    /**
     * Doc 21 Phase H2j: its gift cards given, as its invoice is paid in full -
     * each card's number, value and whole code, read as it is sent: its job
     * carries only the cards' ids. Always sent: it carries what was bought.
     */
    public const GIFT_CARDS_DELIVERED = 'gift_cards_delivered';

    /** Phase I5: every kind, in the order Settings → eCommerce lists them. */
    public const KINDS = [
        self::ORDER_RECEIVED, self::ORDER_CONFIRMED, self::ORDER_CANCELLED,
        self::PAYMENT_RECEIVED, self::PAYMENT_FAILED, self::PAYMENT_LINK,
        self::ORDER_SHIPPED, self::ORDER_READY, self::ORDER_DELIVERED, self::DIGITAL_DELIVERED, self::GIFT_CARDS_DELIVERED, self::SERVICE_PERFORMED,
        self::RETURN_REQUESTED, self::RETURN_APPROVED, self::RETURN_REJECTED, self::RETURN_RECEIVED, self::RETURN_CANCELLED, self::RETURN_REPLACED, self::RETURN_REPAIRED,
        self::REFUND_COMPLETED,
    ];

    /**
     * Phase I5: those the business may stop sending. The rest always go: each
     * carries what the customer needs - their order's receipt, what to pay or
     * collect, their product, a link to pay, an answer to their request, or
     * their money.
     */
    public const OPTIONAL = [self::ORDER_CONFIRMED, self::PAYMENT_RECEIVED, self::ORDER_SHIPPED, self::ORDER_DELIVERED, self::SERVICE_PERFORMED];

    /** Phase I5: the most of the business's own words one takes. */
    public const MAX_WORDS = 1000;

    public const QUEUED = 'queued';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    protected $fillable = [
        'kind',
        'to',
        'status',
        'sent_at',
        'error',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(EcommerceOrder::class, 'ecommerce_order_id');
    }
}
