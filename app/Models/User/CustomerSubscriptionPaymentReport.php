<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer's word that they paid a subscription's invoice (Doc 20 section
 * 20.25 - Phase G3a), on the page its secure link opens, without signing in:
 * how much, on what day, into which of the accounts the page shows - none:
 * another way - their reference, name and note, and where from. Reported
 * until the business records the payment (recorded, with it) or says it
 * never reached them (not received, with why: a failed payment - 20.26).
 * One reported at a time on an invoice; the customer never changes it.
 */
class CustomerSubscriptionPaymentReport extends Model
{
    public const REPORTED = 'reported';

    public const RECORDED = 'recorded';

    public const NOT_RECEIVED = 'not_received';

    protected $fillable = [
        'workspace_id',
        'sales_document_id',
        'status',
        'payment_account_id',
        'account_name',
        'amount',
        'currency',
        'paid_on',
        'reference',
        'name',
        'note',
        'ip_address',
        'user_agent',
        'sales_payment_id',
        'handled_by',
        'handled_at',
        'reason',
    ];

    protected $casts = [
        'workspace_id'       => 'integer',
        'sales_document_id'  => 'integer',
        'payment_account_id' => 'integer',
        'amount'             => 'decimal:2',
        'paid_on'            => 'date',
        'sales_payment_id'   => 'integer',
        'handled_by'         => 'integer',
        'handled_at'         => 'datetime',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class, 'sales_document_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SalesPayment::class, 'sales_payment_id');
    }

    /** Where they said it went, as the page showed it: one of its accounts, or another way. */
    public function into(): string
    {
        return $this->account_name ?? 'another way';
    }
}
