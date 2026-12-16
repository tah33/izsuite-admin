<?php

namespace App\Models\User;

use App\Enums\TaxTreatment;
use App\Models\Concerns\HasFiles;
use App\Models\Concerns\RecordsAuthors;
use App\Services\User\Workspaces\WorkspaceSequence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer, a supplier, or both, of one business (Doc 03) - the one record
 * every app that deals with them points at, so the same contact is never kept
 * twice.
 *
 * Each has a Contact Number, C-00001 onwards within its business, given when
 * it is made and never given out again. Its addresses and tax country are
 * country codes (see App\Support\Countries); a shipping address marked "same
 * as billing" is the billing one, and its own fields stay empty. Its tax
 * treatment is one of Doc 11's (see TaxTreatment), or none. Its attachments
 * are files in the "attachments" collection.
 *
 * One merged into another (Doc 17 Phase C3, see ContactMergeService) is kept,
 * archived, with its financial records: merged_into_id names the one it was
 * merged into, and it no longer changes.
 *
 * An individual's birthday (Doc 21 Phase B1) is its day and month, with the
 * year when known; a business has none. Its customer groups are Marketing's.
 */
class Contact extends Model
{
    use HasFiles;
    use RecordsAuthors;

    public const TYPE_BUSINESS = 'business';

    public const TYPE_INDIVIDUAL = 'individual';

    public const TYPES = [self::TYPE_BUSINESS, self::TYPE_INDIVIDUAL];

    public const ROLE_CUSTOMER = 'customer';

    public const ROLE_SUPPLIER = 'supplier';

    public const ROLE_BOTH = 'both';

    public const ROLES = [self::ROLE_CUSTOMER, self::ROLE_SUPPLIER, self::ROLE_BOTH];

    /** The longest payment terms a contact can have, in days. */
    public const MAX_PAYMENT_TERMS = 365;

    /** The workspace_sequences counter its numbers come from. */
    public const NUMBER_SEQUENCE = 'contact';

    /** Going over the credit limit lets the sale through, saying so (Doc 16 section 16.21). */
    public const CREDIT_WARN = 'warn';

    /** Going over the credit limit refuses the sale, unless someone who may override it gives a reason. */
    public const CREDIT_BLOCK = 'block';

    public const SHIPPING_FIELDS = [
        'shipping_line1', 'shipping_line2', 'shipping_city', 'shipping_state', 'shipping_postal_code', 'shipping_country',
    ];

    /** Everything but the number, which is given, never chosen. */
    protected $fillable = [
        'workspace_id',
        'contact_type',
        'role',
        'name',
        'trading_name',
        'contact_person',
        'job_title',
        'email',
        'phone',
        'alt_phone',
        'website',
        'preferred_language',
        'tags',
        'birthday_day',
        'birthday_month',
        'birth_year',
        'billing_line1',
        'billing_line2',
        'billing_city',
        'billing_state',
        'billing_postal_code',
        'billing_country',
        'shipping_same_as_billing',
        ...self::SHIPPING_FIELDS,
        'sales_currency',
        'customer_payment_terms',
        // Credit control, the full Sales app's (Doc 16 Phase G1): see CustomerCredit.
        'credit_limit',
        'credit_sales',
        'credit_action',
        'credit_warning',
        'purchase_currency',
        'supplier_payment_terms',
        'tax_number',
        'tax_country',
        'tax_treatment',
        'tax_exemption_number',
        'notes',
        'is_active',
    ];

    /** The column defaults, so a contact just made reads the same as one fetched. */
    protected $attributes = [
        'contact_type'             => self::TYPE_BUSINESS,
        'role'                     => self::ROLE_CUSTOMER,
        'shipping_same_as_billing' => true,
        'credit_sales'             => true,
        'credit_action'            => self::CREDIT_WARN,
        'is_active'                => true,
    ];

    protected $casts = [
        'tags'                     => 'array',
        'birthday_day'             => 'integer',
        'birthday_month'           => 'integer',
        'birth_year'               => 'integer',
        'shipping_same_as_billing' => 'boolean',
        'credit_sales'             => 'boolean',
        'customer_payment_terms'   => 'integer',
        'supplier_payment_terms'   => 'integer',
        'tax_treatment'            => TaxTreatment::class,
        'is_active'                => 'boolean',
        'merged_at'                => 'datetime',
    ];

    public static function formatNumber(int $number): string
    {
        return sprintf('C-%05d', $number);
    }

    protected static function booted(): void
    {
        static::creating(function (self $contact) {
            $contact->contact_number ??= self::formatNumber(app(WorkspaceSequence::class)->next($contact->workspace_id, self::NUMBER_SEQUENCE));
        });
    }

    public function isCustomer(): bool
    {
        return $this->role !== self::ROLE_SUPPLIER;
    }

    public function isSupplier(): bool
    {
        return $this->role !== self::ROLE_CUSTOMER;
    }

    /** Merged into another contact (Doc 17 Phase C3): kept for its records, no longer changed. */
    public function isMerged(): bool
    {
        return $this->merged_into_id !== null;
    }

    /**
     * The treatment its new sales take their tax from, ahead of the item's and
     * the business's (Doc 11 section 11): the one chosen for it - or Exempt,
     * with a tax exemption number and none chosen. Null for the standard one.
     */
    public function salesTaxTreatment(): ?TaxTreatment
    {
        $treatment = $this->tax_treatment ?? ($this->tax_exemption_number ? TaxTreatment::Exempt : null);

        return $treatment === TaxTreatment::Standard ? null : $treatment;
    }

    /** The tax treatment a purchase from it starts with (Doc 09 section 14): the one chosen for it. Null for the standard one. */
    public function purchaseTaxTreatment(): ?TaxTreatment
    {
        return $this->tax_treatment === TaxTreatment::Standard ? null : $this->tax_treatment;
    }

    /** Those whose role is exactly $role - "customer" leaves out contacts that are both. */
    public function scopeOfRole(Builder $query, string $role): Builder
    {
        return $query->where('role', $role);
    }

    // ── Relationships ──

    /** The business it belongs to. */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** The sales documents made out to it - any type, any status. */
    public function salesDocuments(): HasMany
    {
        return $this->hasMany(SalesDocument::class);
    }

    /** What the business bought from it - any status. */
    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class);
    }

    /** The expenses it was paid on as payee - any status. */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /** The contact it was merged into, if it was. */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id');
    }

    /** Who merged it. */
    public function merger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'merged_by');
    }

    /** The contacts merged into it, the latest first. */
    /** Doc 21 Phase B1: the customer groups it is in. */
    public function customerGroups(): BelongsToMany
    {
        return $this->belongsToMany(CustomerGroup::class, 'customer_group_contacts')->withPivot('added_by', 'added_at');
    }

    public function mergedContacts(): HasMany
    {
        return $this->hasMany(self::class, 'merged_into_id')->latest('merged_at')->latest('id');
    }
}
