<?php

namespace App\Models\User;

use App\Enums\FileCollection;
use App\Models\Admin\Currency;
use App\Models\Billing\Package;
use App\Models\Billing\PackageVersion;
use App\Models\Billing\SubscriptionInvoice;
use App\Models\Billing\WorkspaceSubscription;
use App\Models\Concerns\HasFiles;
use App\Services\User\Apps\ProvisionWorkspaceApps;
use App\Support\BusinessStatus;
use App\Support\RegionalDefaults;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * A business workspace: the business's plan, the apps it has turned on, its
 * base currency and tax choice, and its own data - locations, settings, staff,
 * contacts, items, payment accounts and files - kept apart from the owner's
 * other businesses. Deleting it deletes that data too.
 *
 * Its own files are its logo (the "logo" collection); businessFiles() is every
 * file of the business, whatever record it belongs to.
 *
 * Only name and user_id are fillable: the plan changes through
 * SyncAppsWithPackage's callers, nav_version only ever goes up by one, the
 * currencies through BusinessSetupService, the tax settings through
 * TaxSettingService, the regional ones through RegionalSettingService and the
 * setup progress through SetupService.
 */
class Workspace extends Model
{
    use HasFiles;

    /** Taxes are used: tax fields show (Doc 01 section 12). */
    public const TAXES_ENABLED = 'enabled';

    /** Taxes are not used: tax fields are hidden, never deleted. */
    public const TAXES_DISABLED = 'disabled';

    /** Not decided yet - "Set Up Later". Tax fields stay hidden meanwhile. */
    public const TAXES_LATER = 'later';

    public const TAX_MODES = [self::TAXES_ENABLED, self::TAXES_DISABLED, self::TAXES_LATER];

    /**
     * Whether prices are entered without tax, which is added on top, or with
     * it, which is worked out of them (Doc 11 section 9).
     */
    public const PRICE_TAX_MODES = ['exclusive', 'inclusive'];

    /** Tax rounded to the cent on each line, or once on a document's total. */
    public const TAX_ROUNDINGS = ['line', 'total'];

    /** Times as 14:05 or as 2:05 PM (Doc 11 section 5). */
    public const TIME_FORMATS = ['24h', '12h'];

    /** The day a week starts on, and its Carbon day number. */
    public const WEEK_STARTS = ['monday' => 1, 'sunday' => 0, 'saturday' => 6];

    /** How many decimals an exchange rate is kept to (Doc 11 section 7). */
    public const RATE_PRECISIONS = [2, 3, 4, 5, 6, 7, 8];

    /** What items' barcodes are checked against (Doc 11 section 18): anything, or an EAN-13 or UPC-A with its check digit. */
    public const BARCODE_FORMATS = ['any', 'ean13', 'upca'];

    /**
     * The First-Time Business Setup's steps, in order, with their names (Doc
     * 11 section 3). Only the payment account may be skipped; the rest are
     * required.
     */
    public const SETUP_STEPS = [
        'business'        => 'Business Information',
        'regional'        => 'Country and Regional Settings',
        'currency'        => 'Base Currency',
        'taxes'           => 'Tax Selection',
        'location'        => 'Primary Location',
        'documents'       => 'Document Defaults',
        'payment_account' => 'Payment Account',
        'review'          => 'Review and Complete',
    ];

    protected $fillable = [
        'name',
        'user_id',
    ];

    protected $casts = [
        'nav_version'           => 'integer',
        'additional_currencies' => 'array',
        'brands_enabled'          => 'boolean',
        'warranty_enabled'        => 'boolean',
        'units'                   => 'array',
        'sku_auto'                => 'boolean',
        'withholding_tax'         => 'boolean',
        'fiscal_year_start_month' => 'integer',
        'rate_precision'          => 'integer',
        'setup_completed_at'      => 'datetime',
    ];

    /**
     * Every new business starts on Billing Starter (Doc 01 section 3), with the
     * Lite apps of its plan turned on, and on the platform's default currency.
     */
    protected static function booted(): void
    {
        static::creating(function (self $workspace) {
            $workspace->package_id ??= Package::where('key', Package::STARTER)->value('id');
            $workspace->base_currency ??= Currency::active()->default()->value('code') ?? 'USD';
            $workspace->tax_mode ??= self::TAXES_LATER;
            $workspace->price_tax_mode ??= 'exclusive';
            $workspace->tax_rounding ??= 'line';

            foreach ([...RegionalDefaults::BASE, 'rate_precision' => 6] as $setting => $value) {
                $workspace->{$setting} ??= $value;
            }

            // Item settings (Doc 11 section 18): warranties on, SKUs typed in, any barcode.
            $workspace->warranty_enabled ??= true;
            $workspace->sku_auto ??= false;
            $workspace->sku_prefix ??= 'SKU-';
            $workspace->barcode_format ??= 'any';

            // Doc 15 section 15.6: every business starts Active.
            $workspace->status ??= BusinessStatus::ACTIVE;
        });

        static::created(fn (self $workspace) => app(ProvisionWorkspaceApps::class)->handle($workspace));

        // The cached sidebar carries the business's name, currencies, tax
        // choices, whether it uses brands and warranties, how it writes dates,
        // times, numbers and rates, and whether it is set up, so a change to
        // any of them needs a fresh one.
        static::updating(function (self $workspace) {
            if ($workspace->isDirty([
                'name', 'base_currency', 'additional_currencies', 'tax_mode', 'withholding_tax', 'brands_enabled', 'warranty_enabled',
                'date_format', 'time_format', 'number_format', 'rate_precision', 'setup_completed_at',
            ])) {
                $workspace->nav_version = $workspace->nav_version + 1;
            }
        });
    }

    /** The codes it can take or pay in: the base currency first, then the others. */
    public function currencyCodes(): array
    {
        return array_values(array_unique([$this->base_currency, ...($this->additional_currencies ?? [])]));
    }

    /** The business's ID as people quote it (Doc 11 section 4): BW-000012. */
    public function businessId(): string
    {
        return sprintf('BW-%06d', $this->id);
    }

    /**
     * Its Regional and Localization settings (Doc 11 section 5): date, time
     * and number formats, the day its week starts, its paper and the month
     * its fiscal year starts.
     */
    public function regional(): array
    {
        return $this->only(array_keys(RegionalDefaults::BASE));
    }

    /** The Carbon number of the day its week starts on: Monday (1) unless it says otherwise. */
    public function weekStartDay(): int
    {
        return self::WEEK_STARTS[$this->week_start] ?? self::WEEK_STARTS['monday'];
    }

    public function usesTaxes(): bool
    {
        return $this->tax_mode === self::TAXES_ENABLED;
    }

    /** Whether its First-Time Business Setup is finished (Doc 11 section 3). */
    public function isSetUp(): bool
    {
        return $this->setup_completed_at !== null;
    }

    /** The setup step it has reached - Business Information until it has finished one. */
    public function setupStep(): string
    {
        return isset(self::SETUP_STEPS[$this->setup_step ?? '']) ? $this->setup_step : array_key_first(self::SETUP_STEPS);
    }

    // ── Relationships ──

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /** The version of its plan it stays on (Doc 15 Phase E3b); none, its plan's terms as they stand. */
    public function packageVersion(): BelongsTo
    {
        return $this->belongsTo(PackageVersion::class);
    }

    /**
     * The plan terms it is held to - its limits, branding, levels and grace
     * (Doc 15 Phase E3b): the version of its plan it stayed on as a newer one
     * started, or else its plan's terms as they stand.
     */
    public function terms(): Package|PackageVersion|null
    {
        $version = $this->package_version_id ? $this->packageVersion : null;

        return $version && $version->package_id === $this->package_id ? $version : $this->package;
    }

    /** Where its izSuite invoices go (Doc 13 section 11). */
    public function billing(): HasOne
    {
        return $this->hasOne(WorkspaceBilling::class);
    }

    /** Its subscription to a paid plan (Doc 13 Phase C), if it ever had one. */
    public function subscription(): HasOne
    {
        return $this->hasOne(WorkspaceSubscription::class);
    }

    /** izSuite's invoices to it for its subscription. */
    public function subscriptionInvoices(): HasMany
    {
        return $this->hasMany(SubscriptionInvoice::class);
    }

    /** One row per app family the business has turned on, now or before. */
    public function workspaceApps(): HasMany
    {
        return $this->hasMany(WorkspaceApp::class);
    }

    public function appLogs(): HasMany
    {
        return $this->hasMany(WorkspaceAppLog::class);
    }

    public function locations(): HasMany
    {
        return $this->hasMany(Location::class);
    }

    public function businessSetting(): HasOne
    {
        return $this->hasOne(BusinessSetting::class);
    }

    public function staff(): HasMany
    {
        return $this->hasMany(UserStaff::class);
    }

    /** Its roles (Doc 12 section 10): the default templates and those it added. */
    public function roles(): HasMany
    {
        return $this->hasMany(WorkspaceRole::class);
    }

    /** Who belongs to it, with which role (Doc 12 section 4) - its owner included. */
    public function members(): HasMany
    {
        return $this->hasMany(WorkspaceMember::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }

    public function itemCategories(): HasMany
    {
        return $this->hasMany(ItemCategory::class);
    }

    public function itemBrands(): HasMany
    {
        return $this->hasMany(ItemBrand::class);
    }

    public function paymentAccounts(): HasMany
    {
        return $this->hasMany(PaymentAccount::class);
    }

    public function taxRates(): HasMany
    {
        return $this->hasMany(TaxRate::class);
    }

    /** The rates of its other currencies, every one entered, by date. */
    public function exchangeRates(): HasMany
    {
        return $this->hasMany(ExchangeRate::class);
    }

    /** Settings > Sales - none until they are first saved. */
    public function salesSetting(): HasOne
    {
        return $this->hasOne(SalesSetting::class);
    }

    /** Settings > CRM (Doc 17 Phase A1). */
    public function crmSetting(): HasOne
    {
        return $this->hasOne(CrmSetting::class);
    }

    /** Its lead sources, lost reasons and activity types (Doc 17 Phase A1). */
    public function crmOptions(): HasMany
    {
        return $this->hasMany(CrmOption::class);
    }

    /** Its opportunity pipelines (Doc 17 Phase A2). */
    public function crmPipelines(): HasMany
    {
        return $this->hasMany(CrmPipeline::class);
    }

    /** Its leads (Doc 17 Phase B1). */
    public function crmLeads(): HasMany
    {
        return $this->hasMany(CrmLead::class);
    }

    /** Its opportunities (Doc 17 Phase C1). */
    public function crmOpportunities(): HasMany
    {
        return $this->hasMany(CrmOpportunity::class);
    }

    /** Its CRM activities (Doc 17 Phase E1). */
    public function crmActivities(): HasMany
    {
        return $this->hasMany(CrmActivity::class);
    }

    /** Its CRM e-mail templates (Doc 17 Phase F3b). */
    public function crmEmailTemplates(): HasMany
    {
        return $this->hasMany(CrmEmailTemplate::class);
    }

    /** Its lead assignment rules (Doc 17 Phase I1). */
    public function crmAssignmentRules(): HasMany
    {
        return $this->hasMany(CrmAssignmentRule::class);
    }

    /** Its lead scoring rules (Doc 17 Phase I2). */
    public function crmScoringRules(): HasMany
    {
        return $this->hasMany(CrmScoringRule::class);
    }

    /** Its contacts' and leads' marketing consent answers (Doc 17 Phase I3). */
    public function marketingConsents(): HasMany
    {
        return $this->hasMany(MarketingConsent::class);
    }

    /** Its own fields for leads and opportunities (Doc 17 Phase I4). */
    public function crmCustomFields(): HasMany
    {
        return $this->hasMany(CrmCustomField::class);
    }

    /** Settings → Point of Sale (Doc 18 Phase A1). */
    public function posSetting(): HasOne
    {
        return $this->hasOne(PosSetting::class);
    }

    /** Its POS payment methods (Doc 18 Phase A1). */
    public function posPaymentMethods(): HasMany
    {
        return $this->hasMany(PosPaymentMethod::class);
    }

    /** Settings → eCommerce (Doc 19 Phase A1). */
    public function ecommerceSetting(): HasOne
    {
        return $this->hasOne(EcommerceSetting::class);
    }

    /** Settings → Customer Subscriptions (Doc 20 Phase A1). */
    public function customerSubscriptionSetting(): HasOne
    {
        return $this->hasOne(CustomerSubscriptionSetting::class);
    }

    /** The subscription plans it sells to its customers (Doc 20 Phase A1). */
    public function customerPlans(): HasMany
    {
        return $this->hasMany(CustomerPlan::class);
    }

    /** What its plans' metered lines measure (Doc 20 Phase A2). */
    public function customerUsageMetrics(): HasMany
    {
        return $this->hasMany(CustomerUsageMetric::class);
    }

    /** Its customers' subscriptions to its plans (Doc 20 Phase B1). */
    public function customerSubscriptions(): HasMany
    {
        return $this->hasMany(CustomerSubscription::class);
    }

    /** Its online storefronts (Doc 19 Phase A1). */
    public function storefronts(): HasMany
    {
        return $this->hasMany(Storefront::class);
    }

    /** Where its storefronts ship, and how (Doc 19 Phase D1). */
    public function shippingZones(): HasMany
    {
        return $this->hasMany(ShippingZone::class);
    }

    public function shippingMethods(): HasMany
    {
        return $this->hasMany(ShippingMethod::class);
    }

    /** Its locations its storefronts' customers may collect from (Doc 19 Phase D1). */
    public function pickupPoints(): HasMany
    {
        return $this->hasMany(PickupPoint::class);
    }

    /** How its storefronts' customers pay without a gateway (Doc 19 Phase D2). */
    public function ecommercePaymentMethods(): HasMany
    {
        return $this->hasMany(EcommercePaymentMethod::class);
    }

    /** The orders placed on its storefronts (Doc 19 Phase D4). */
    public function ecommerceOrders(): HasMany
    {
        return $this->hasMany(EcommerceOrder::class);
    }

    /** How each kind of document is numbered - a row only where a default was changed. */
    public function documentNumbering(): HasMany
    {
        return $this->hasMany(DocumentNumbering::class);
    }

    /** Its quotations, proforma invoices, invoices and credit notes. */
    public function salesDocuments(): HasMany
    {
        return $this->hasMany(SalesDocument::class);
    }

    /** Its sales orders' delivery notes (Doc 16 Phase C). */
    public function salesDeliveries(): HasMany
    {
        return $this->hasMany(SalesDelivery::class);
    }

    public function customerAdvances(): HasMany
    {
        return $this->hasMany(CustomerAdvance::class);
    }

    public function salesAllocations(): HasMany
    {
        return $this->hasMany(SalesAllocation::class);
    }

    /** Settings > Purchases - none until they are first saved. */
    public function purchaseSetting(): HasOne
    {
        return $this->hasOne(PurchaseSetting::class);
    }

    /** What it bought from its suppliers (Purchases Lite). */
    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class);
    }

    public function withholdingTaxes(): HasMany
    {
        return $this->hasMany(WithholdingTax::class);
    }

    /** Customer payments and the refunds paid out of credit notes. */
    public function salesPayments(): HasMany
    {
        return $this->hasMany(SalesPayment::class);
    }

    /** What it paid its suppliers against their purchases (Purchases Lite). */
    public function supplierPayments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class);
    }

    /** Settings > Expenses - none until they are first saved. */
    public function expenseSetting(): HasOne
    {
        return $this->hasOne(ExpenseSetting::class);
    }

    /** Its one list of expense categories. */
    public function expenseCategories(): HasMany
    {
        return $this->hasMany(ExpenseCategory::class);
    }

    /** Its one list of payment terms, for sales, purchases and expenses alike. */
    public function paymentTerms(): HasMany
    {
        return $this->hasMany(PaymentTerm::class);
    }

    /** What it spent on running itself (Expenses Lite). */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /** What it paid its payees against their expenses (Expenses Lite). */
    public function expensePayments(): HasMany
    {
        return $this->hasMany(ExpensePayment::class);
    }

    public function accountTransfers(): HasMany
    {
        return $this->hasMany(AccountTransfer::class);
    }

    /** Every account's history: each money in or out. */
    public function accountTransactions(): HasMany
    {
        return $this->hasMany(AccountTransaction::class);
    }

    /** How each type of its documents looks - a row only where a default was changed. */
    public function documentTemplates(): HasMany
    {
        return $this->hasMany(DocumentTemplate::class);
    }

    /** Settings > Email - none until first saved. */
    public function emailSetting(): HasOne
    {
        return $this->hasOne(EmailSetting::class);
    }

    public function documentEmails(): HasMany
    {
        return $this->hasMany(DocumentEmail::class);
    }

    public function documentLinks(): HasMany
    {
        return $this->hasMany(DocumentLink::class);
    }

    /** What its customers did through secure links (Doc 16 Phase G2). */
    public function customerResponses(): HasMany
    {
        return $this->hasMany(CustomerResponse::class);
    }

    /** Every file the business keeps, whichever record it belongs to - what its storage counts. */
    public function businessFiles(): HasMany
    {
        return $this->hasMany(WorkspaceFile::class);
    }

    /** Every change to its status, by the admin panel (Doc 15 section 15.6). */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(WorkspaceStatusChange::class);
    }

    /** The support cases about it, opened from the app or by izSuite staff (Doc 15 section 15.22). */
    public function supportCases(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    /** izSuite support's sessions in it (Doc 15 section 15.22). */
    public function supportSessions(): HasMany
    {
        return $this->hasMany(SupportSession::class);
    }

    /** The logo on its documents and pages (Settings > Business). */
    public function logo(): MorphOne
    {
        return $this->fileIn(FileCollection::Logo);
    }

    /**
     * Only the owner can open a business for now: staff are records without a
     * login. When staff can sign in, their access is decided here.
     */
    public function isOwnedBy(User $user): bool
    {
        return $this->user_id === $user->id;
    }
}
