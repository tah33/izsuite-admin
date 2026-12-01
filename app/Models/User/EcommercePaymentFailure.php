<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One time an online order's payment was marked failed (Doc 19 Phase J4a,
 * for Payment Failures - section 19.41): by Confirm Orders' Mark as Failed
 * (Phase F3), or as not received after its customer reported paying through
 * its payment link (F6b, `reported`). Kept with the payment method it was by
 * as it was then, what the order still owed, why and by whom. Never changed.
 */
class EcommercePaymentFailure extends Model
{
    protected $fillable = [
        'ecommerce_order_id',
        'ecommerce_payment_method_id',
        'method_name',
        'method_type',
        'reported',
        'owed',
        'currency',
        'reason',
        'created_by',
    ];

    protected $casts = [
        'ecommerce_order_id'          => 'integer',
        'ecommerce_payment_method_id' => 'integer',
        'reported'                    => 'boolean',
        'owed'                        => 'decimal:2',
        'created_by'                  => 'integer',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(EcommerceOrder::class, 'ecommerce_order_id');
    }
}
