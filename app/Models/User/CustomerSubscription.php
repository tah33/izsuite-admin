<?php

namespace App\Models\User;

use App\Models\Concerns\HasFiles;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's subscription to one of the business's plans (Doc 20 sections
 * 20.9 to 20.12 - Phases B1 and B2): numbered by Settings → Customer
 * Subscriptions' prefix (SUB-00001), for one customer (a contact), at one
 * location, in its plan's currency, with its salesperson and sales team, its
 * own billing address (none: its customer's) and its attachments.
 *
 * It keeps the lines of the plan version it was made on (its lines), each
 * per-unit or tiered one at its own quantity, and the add-ons its customer
 * took (its add-ons), with the plan's interval and timing. Its discount - a
 * percentage, or an amount each period - comes off the recurring charges that
 * take one (discount_amount). Its amount is what each period's recurring
 * charges come to after it, before tax - metered usage and one-time add-ons
 * aside. It is billed from its start date; its first full period starts on
 * its billing anchor, the days before it are not billed.
 *
 * Draft, then Active: activation keeps who did it, when, from where (its
 * source), how the customer agreed, and the plan version agreed, and sets the
 * day its first recurring invoice is due. A draft can be deleted; an active
 * subscription is kept - its details changed, its terms as activated.
 */
class CustomerSubscription extends Model
{
    use HasFiles;

    public const DRAFT = 'draft';

    public const ACTIVE = 'active';

    public const STATUSES = [self::DRAFT, self::ACTIVE];

    /** How its recurring invoices are made (20.13): a draft for review, issued, or issued and e-mailed. */
    public const INVOICE_DRAFT = 'draft';

    public const INVOICE_ISSUE = 'issue';

    public const INVOICE_ISSUE_EMAIL = 'issue_email';

    public const INVOICE_METHODS = [self::INVOICE_DRAFT, self::INVOICE_ISSUE, self::INVOICE_ISSUE_EMAIL];

    /** Its payments are recorded against each of its invoices: a payment gateway's saved payment methods are still to come (20.24). */
    public const COLLECT_MANUAL = 'manual';

    /** Made by hand on the Subscriptions page. */
    public const SOURCE_MANUAL = 'manual';

    /** The workspace_sequences counter its numbers come from. */
    public const NUMBER_SEQUENCE = 'customer_subscription';

    /** Phase B2: its discount - a percentage of each period's charges that take one, or an amount off them. */
    public const PERCENT = 'percent';

    public const AMOUNT = 'amount';

    public const DISCOUNTS = [self::PERCENT, self::AMOUNT];

    protected $fillable = [
        'number',
        'contact_id',
        'customer_plan_id',
        'plan_version',
        'location_id',
        'salesperson_id',
        'sales_team_id',
        'billing_address',
        'currency',
        'status',
        'start_date',
        'anchor_date',
        'interval_count',
        'interval_unit',
        'timing',
        'invoice_method',
        'payment_collection',
        'payment_terms',
        'customer_reference',
        'notes',
        'discount_type',
        'discount_value',
        'discount_amount',
        'amount',
        'next_invoice_date',
        'activated_at',
        'activated_by',
        'activation_source',
        'agreement',
        'created_by',
        'updated_by',
    ];

    protected $attributes = [
        'status'             => self::DRAFT,
        'invoice_method'     => self::INVOICE_DRAFT,
        'payment_collection' => self::COLLECT_MANUAL,
        'discount_amount'    => '0.00',
        'amount'             => '0.00',
    ];

    protected $casts = [
        'plan_version'      => 'integer',
        'interval_count'    => 'integer',
        'payment_terms'     => 'integer',
        'billing_address'   => 'array',
        'discount_value'    => 'decimal:2',
        'discount_amount'   => 'decimal:2',
        'amount'            => 'decimal:2',
        'start_date'        => 'date:Y-m-d',
        'anchor_date'       => 'date:Y-m-d',
        'next_invoice_date' => 'date:Y-m-d',
        'activated_at'      => 'datetime',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(CustomerPlan::class, 'customer_plan_id');
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function salesTeam(): BelongsTo
    {
        return $this->belongsTo(SalesTeam::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function activator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }

    /** What it bills each period, from its plan version's lines. */
    public function lines(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionLine::class)->where('is_addon', false)->orderBy('position')->orderBy('id');
    }

    /** The plan's add-ons its customer took. */
    public function addons(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionLine::class)->where('is_addon', true)->orderBy('position')->orderBy('id');
    }

    /** Its lines, then its add-ons. */
    public function allLines(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionLine::class)->orderBy('is_addon')->orderBy('position')->orderBy('id');
    }

    /** Phase C1: its billing periods that have come to be invoiced, the latest first. */
    public function periods(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionPeriod::class)->orderByDesc('sequence');
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }
}
