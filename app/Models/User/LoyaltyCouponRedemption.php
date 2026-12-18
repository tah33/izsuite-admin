<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Doc 21 Phase G2a: a coupon taken on a sale. A draft's is not yet redeemed;
 * its sale made, it is a use until the sale is voided, which releases it.
 * Its channel: Sales, or the Point of Sale (Phase G2c), whose sales are made
 * at once.
 */
class LoyaltyCouponRedemption extends Model
{
    public const SALES = 'sales';

    public const POS = 'pos';

    /** Doc 21 Phase G2e: at the online store's checkout - a use as its order is placed. */
    public const STORE = 'store';

    protected $fillable = [
        'workspace_id',
        'coupon_id',
        'code',
        'channel',
        'sales_document_id',
        'ecommerce_order_id',
        'contact_id',
        'amount',
        'currency',
        'base_amount',
        'redeemed_at',
        'released_at',
    ];

    protected $casts = [
        'coupon_id'         => 'integer',
        'sales_document_id' => 'integer',
        'ecommerce_order_id' => 'integer',
        'contact_id'        => 'integer',
        'amount'            => 'decimal:2',
        'base_amount'       => 'decimal:2',
        'redeemed_at'       => 'datetime',
        'released_at'       => 'datetime',
    ];

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCoupon::class, 'coupon_id');
    }

    public function salesDocument(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class);
    }

    /** Doc 21 Phase G2e: the online order it was taken on - its invoice linked once it is confirmed. */
    public function ecommerceOrder(): BelongsTo
    {
        return $this->belongsTo(EcommerceOrder::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
