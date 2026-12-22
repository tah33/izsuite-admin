<?php

namespace App\Models\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\Concerns\AtLocation;
use App\Models\Concerns\HasAuthors;
use App\Models\Concerns\HasFiles;
use App\Models\Concerns\MadeByApp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * A quotation, proforma invoice, invoice or credit note of one business (Doc
 * 08). Its totals are worked out by SalesCalculator from its lines - never
 * taken from the form - in its own currency and, at its exchange rate, in the
 * business's base currency.
 *
 * A credit note's source is the invoice it credits. What an invoice has been
 * paid, withheld, credited and refunded - and what a credit note has applied
 * and refunded - is kept up to date by InvoiceSettlement.
 *
 * A draft has no number. Issuing an invoice, or first sending a quotation or
 * proforma, numbers it and keeps the business and the customer as they were
 * then (business_snapshot, customer_snapshot); later changes to either never
 * reach it. An issued invoice's amounts are locked.
 *
 * document_date, due_date and expiry_date are left as the "2026-10-28"
 * strings the columns hold: a date cast would store them with a time on
 * SQLite, and comparing them with today would go wrong there. Its attachments
 * are files in the "attachments" collection.
 */
class SalesDocument extends Model
{
    /**
     * The fields only the full Sales app keeps on a document (Doc 16 Phase A):
     * Sales Lite's form leaves them as they are.
     */
    public const FULL_FIELDS = ['salesperson_id', 'sales_team_id', 'billing_address', 'shipping_address', 'expected_delivery_date', 'shipping_method', 'shipping_terms'];

    /** The parts of an address a document keeps. */
    public const ADDRESS_PARTS = ['line1', 'line2', 'city', 'state', 'postal_code', 'country'];

    use AtLocation;
    use HasAuthors;
    use HasFiles;
    use MadeByApp;

    /** The family whose app makes them (MadeByApp). */
    protected const APP_FAMILY = 'sales';

    public const PAYMENT_NOT_APPLICABLE = 'not_applicable';

    public const PAYMENT_UNPAID = 'unpaid';

    /** Everything the form, a status change or a settlement sets; totals are SalesCalculator's. */
    protected $fillable = [
        'type',
        'number',
        'revision',
        'status',
        'payment_status',
        // A sales order's, beside its status (Doc 16 Phase B): see SalesOrderProgress.
        'delivery_status',
        'invoice_status',
        'contact_id',
        'location_id',
        'document_date',
        'due_date',
        'expiry_date',
        'payment_terms',
        'currency',
        'exchange_rate',
        'exchange_rate_date',
        'exchange_rate_source',
        'price_tax_mode',
        'tax_rounding',
        'customer_reference',
        'sales_reference',
        // The full Sales app's (Doc 16 Phase A).
        'salesperson_id',
        'sales_team_id',
        'billing_address',
        'shipping_address',
        'expected_delivery_date',
        'shipping_method',
        'shipping_terms',
        'discount_type',
        'discount_value',
        'subtotal',
        'discount_total',
        'coupon_discount',
        'points_redeemed',
        'points_discount',
        // The referral code its customer gave (Doc 21 Phase H3e): its referral is recorded as it is issued.
        'referral_code',
        'tax_total',
        'grand_total',
        'net_total',
        'base_grand_total',
        'base_tax_total',
        'base_net_total',
        'taxes',
        'amount_paid',
        'withholding_amount',
        'credited_amount',
        'applied_amount',
        'refunded_amount',
        'allocated_amount',
        'gift_card_amount',
        'balance_due',
        'notes',
        'internal_notes',
        'terms',
        'payment_instructions',
        'business_snapshot',
        'customer_snapshot',
        'template_snapshot',
        'source_id',
        // The CRM opportunity it was made from (Doc 17 Phase F1), carried to what is converted from it.
        'opportunity_id',
        'status_reason',
        // An invoice billing beyond what its sales order had left: why (Doc 16 Phase B2).
        'over_invoice_reason',
        // A sales order's deposit invoice (Doc 16 Phase D2).
        'is_deposit',
        // Why its discount goes past the user's role's (Doc 16 Phase F2).
        'discount_reason',
        // Why it was issued or confirmed over its customer's credit limit (Doc 16 Phase G1).
        'credit_reason',
        'reason',
        'issued_at',
        'confirmed_at',
        'confirmed_by',
        'created_by',
        'updated_by',
    ];

    protected $attributes = [
        'revision'       => 0,
        'status'         => 'draft',
        'payment_status' => self::PAYMENT_NOT_APPLICABLE,
    ];

    protected $casts = [
        'type'              => DocumentType::class,
        'status'            => SalesDocumentStatus::class,
        'revision'          => 'integer',
        'contact_id'        => 'integer',
        'location_id'       => 'integer',
        'payment_terms'     => 'integer',
        'exchange_rate'     => 'decimal:8',
        'discount_value'    => 'decimal:4',
        'subtotal'          => 'decimal:2',
        'discount_total'    => 'decimal:2',
        'coupon_discount'   => 'decimal:2',
        'points_redeemed'   => 'integer',
        'points_discount'   => 'decimal:2',
        'tax_total'         => 'decimal:2',
        'grand_total'       => 'decimal:2',
        'net_total'         => 'decimal:2',
        'base_grand_total'  => 'decimal:2',
        'base_tax_total'    => 'decimal:2',
        'base_net_total'    => 'decimal:2',
        'taxes'             => 'array',
        'amount_paid'        => 'decimal:2',
        'withholding_amount' => 'decimal:2',
        'credited_amount'    => 'decimal:2',
        'is_deposit'         => 'boolean',
        'applied_amount'     => 'decimal:2',
        'refunded_amount'    => 'decimal:2',
        'allocated_amount'   => 'decimal:2',
        'gift_card_amount'   => 'decimal:2',
        'balance_due'        => 'decimal:2',
        'business_snapshot' => 'array',
        'customer_snapshot' => 'array',
        'billing_address'   => 'array',
        'shipping_address'  => 'array',
        'template_snapshot' => 'array',
        'source_id'         => 'integer',
        'opportunity_id'    => 'integer',
        'issued_at'         => 'datetime',
        'confirmed_at'      => 'datetime',
        'confirmed_by'      => 'integer',
    ];

    public function isDraft(): bool
    {
        return $this->status === SalesDocumentStatus::Draft;
    }

    /**
     * Whether anything settles part of it: a payment, tax withheld, a credit
     * note or an allocation (as InvoiceSettlement keeps them). An online
     * order whose invoice is settled is neither cancelled nor edited (Doc 19
     * Phases F4 and F5).
     */
    public function isSettledAtAll(): bool
    {
        // Doc 21 Phase H2a: what gift cards paid of it, too.
        foreach (['amount_paid', 'withholding_amount', 'credited_amount', 'allocated_amount', 'gift_card_amount'] as $field) {
            if (bccomp((string) ($this->{$field} ?? '0'), '0', 2) > 0) {
                return true;
            }
        }

        return false;
    }

    // ── Relationships ──

    /** Every document but a Point of Sale invoice still waiting for its payment: it is listed once its sale is completed (Doc 18 section 18.18). */
    public function scopeListed(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), '!=', SalesDocumentStatus::PaymentPending->value);
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** The customer. */
    /** Who sold it: a member of the business (Doc 16 Phase A). */
    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function salesTeam(): BelongsTo
    {
        return $this->belongsTo(SalesTeam::class);
    }

    /** Who confirmed it - a sales order (Doc 16 section 16.9). */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** Doc 21 Phase H2j: the gift cards it sold - those taken back too - in the order they were given. */
    public function giftCardsSold(): HasMany
    {
        return $this->hasMany(LoyaltyGiftCard::class, 'sales_document_id')->orderBy('id');
    }

    /** Its lines, in their order. */
    public function lines(): HasMany
    {
        return $this->hasMany(SalesDocumentLine::class)->orderBy('position')->orderBy('id');
    }

    /** Doc 20 Phase G3a: a subscription's invoice's payment reported through its link, waiting for the business - one at a time. */
    public function subscriptionPaymentReport(): HasOne
    {
        return $this->hasOne(CustomerSubscriptionPaymentReport::class, 'sales_document_id')->where('status', CustomerSubscriptionPaymentReport::REPORTED);
    }

    /** A recurring invoice's subscriptions' billing periods (Doc 20 Phases C1 and C2) - several, once combined. */
    public function subscriptionPeriods(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionPeriod::class, 'sales_document_id');
    }

    /** Its earlier versions, oldest first. */
    public function revisions(): HasMany
    {
        return $this->hasMany(SalesDocumentRevision::class)->orderBy('revision');
    }

    /** The CRM opportunity it was made from, or the document it was converted from was (Doc 17 Phase F1). */
    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(CrmOpportunity::class, 'opportunity_id');
    }

    /** The POS return it is the credit note of (Doc 18 Phase G3) - none for any other. */
    public function posReturn(): HasOne
    {
        return $this->hasOne(PosReturn::class, 'credit_note_id');
    }

    /** The coupon taken on it (Doc 21 Phase G2a) - an invoice's, if any. */
    public function couponRedemption(): HasOne
    {
        return $this->hasOne(LoyaltyCouponRedemption::class);
    }

    /** The referral it carries (Doc 21 Phase H3) - its customer's first sale, given a friend's code. */
    public function referral(): HasOne
    {
        return $this->hasOne(LoyaltyReferral::class);
    }

    /** The POS sale it is the invoice of (Doc 18 Phase C2) - none for any other. */
    public function posOrder(): HasOne
    {
        return $this->hasOne(PosOrder::class, 'sales_document_id');
    }

    /** The online order it is the invoice of (Doc 19 Phase F2) - none for any other. */
    public function ecommerceOrder(): HasOne
    {
        return $this->hasOne(EcommerceOrder::class, 'sales_document_id');
    }

    /** The online order's refund it is the credit note of (Doc 19 Phase I2a) - none for any other. */
    public function ecommerceRefund(): HasOne
    {
        return $this->hasOne(EcommerceRefund::class, 'credit_note_id');
    }

    /** The quotation or proforma it was converted from - or, for a credit note, the invoice it credits. */
    public function source(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_id');
    }

    /** The documents converted from it. */
    public function conversions(): HasMany
    {
        return $this->hasMany(self::class, 'source_id')->where('type', '!=', DocumentType::CreditNote->value)->orderBy('id');
    }

    /** A sales order's delivery notes (Doc 16 Phase C), oldest first. */
    public function deliveries(): HasMany
    {
        return $this->hasMany(SalesDelivery::class)->orderBy('id');
    }

    /** An invoice's advances and other credit notes applied to it (Doc 16 Phase D1), the removed ones too, oldest first. */
    public function allocationsIn(): HasMany
    {
        return $this->hasMany(SalesAllocation::class, 'invoice_id')->orderBy('id');
    }

    /** A credit note's credit applied to other invoices (Doc 16 Phase D1), the removed ones too, oldest first. */
    public function allocationsOut(): HasMany
    {
        return $this->hasMany(SalesAllocation::class, 'credit_note_id')->orderBy('id');
    }

    /** An invoice's credit notes, in the order they were made. */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(self::class, 'source_id')->where('type', DocumentType::CreditNote->value)->orderBy('id');
    }

    /** An invoice's payments, or a credit note's refunds - recorded and reversed, oldest first. */
    public function payments(): HasMany
    {
        return $this->hasMany(SalesPayment::class)->orderBy('payment_date')->orderBy('id');
    }

    /** It - or a reminder of it - emailed, newest first. */
    public function emails(): MorphMany
    {
        return $this->morphMany(DocumentEmail::class, 'emailable')->latest('id');
    }

    /** Its secure links, the revoked ones too. */
    public function links(): MorphMany
    {
        return $this->morphMany(DocumentLink::class, 'linkable');
    }

    /** The secure link that still works, if it has one: not revoked, nor expired (Doc 16 Phase G2). */
    public function activeLink(): MorphOne
    {
        return $this->morphOne(DocumentLink::class, 'linkable')
            ->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('id');
    }

    /** What the customer did through its link - answered or commented - oldest first (Doc 16 Phase G2). */
    public function customerResponses(): MorphMany
    {
        return $this->morphMany(CustomerResponse::class, 'linkable')->oldest('id');
    }
}
