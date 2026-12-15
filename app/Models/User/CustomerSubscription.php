<?php

namespace App\Models\User;

use App\Models\Concerns\HasFiles;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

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
 *
 * Phase D1 (20.15): a draft with a trial is started rather than activated -
 * Trialing until the day its trial ends (trial_end_date), billed nothing
 * meanwhile but, where its plan says so, its one-time charges as it starts.
 * Then made active - by hand, or as it ends when its plan converts trials
 * and the customer agreed to be billed (agreed_at) - or Expired; a trial
 * cancelled is Cancelled. Its history keeps each step (events).
 *
 * Phase D2a: its proration policy, as its plan version had it (20.17) -
 * whether the days from its start, or its trial's end, to its anchor are
 * billed: prorated on an invoice of their own, or with its first period's.
 *
 * Phase E2a (20.20): an active one paused - Paused until it is resumed, by
 * hand or by the schedule on the day expected - its billing meanwhile
 * stopped or continued, each pause kept (pauses). Phase E2b: or its term
 * extended - as it resumes, its billing days move on by the days paused
 * (anchors): its anchor_date stays its first full period's first day.
 *
 * Phase E3b: moved to a plan billed at another interval or timing, its
 * interval and timing become the new plan's, and once it has been invoiced
 * its billing begins again from the day that took effect (planAnchors).
 *
 * Phase E4a: moved to its plan's current version's prices by a price change
 * (20.19) - its plan_version that version's - as a billing period begins.
 *
 * Phase E4b (20.21): its term, in billing periods (term_periods, none: it
 * runs until it is cancelled) and its renewal, from its plan version: its
 * current term (term_number) begins with billing period term_sequence. As
 * it ends, a new term begins - by itself (automatic), or as someone allowed
 * to renew it confirmed (renewed_term) - or it expires. Its customer is
 * reminded before (renewal_notice).
 */
class CustomerSubscription extends Model
{
    use HasFiles;

    public const DRAFT = 'draft';

    public const ACTIVE = 'active';

    /** Phase D1: in its trial (20.15). */
    public const TRIALING = 'trialing';

    /** Phase D1: its trial ended without being made active. */
    public const EXPIRED = 'expired';

    public const CANCELLED = 'cancelled';

    /** Phase E1: active, to be cancelled on cancels_on - at the end of its billing period, or on a day chosen (20.22). */
    public const CANCELLATION_SCHEDULED = 'cancellation_scheduled';

    /** Phase E2a: paused (20.20) - its billing stopped or continued meanwhile - until it is resumed (its pause). */
    public const PAUSED = 'paused';

    public const STATUSES = [self::DRAFT, self::TRIALING, self::ACTIVE, self::PAUSED, self::CANCELLATION_SCHEDULED, self::EXPIRED, self::CANCELLED];

    /** Phase G2a: its dunning - Past Due while an invoice of it is overdue (CustomerSubscriptionStanding), shown as its status, active underneath (dunning, from past_due_on). */
    public const PAST_DUE = 'past_due';

    /** Phase G2b: its dunning - suspended for its overdue invoices, a pause the schedule made (CustomerSubscriptionSuspension), shown as its status, paused underneath; reinstated once they are paid. */
    public const SUSPENDED = 'suspended';

    /** Phase E1: when it is cancelled - at once, as its billing period ends, or on a day chosen. */
    public const CANCEL_NOW = 'now';

    public const CANCEL_PERIOD_END = 'period_end';

    public const CANCEL_DATE = 'date';

    public const CANCEL_WHENS = [self::CANCEL_NOW, self::CANCEL_PERIOD_END, self::CANCEL_DATE];

    /** Phase E1: who asked for it to be cancelled. */
    public const REQUESTED_BY = ['customer', 'business'];

    /** How its recurring invoices are made (20.13): a draft for review, issued, or issued and e-mailed. */
    public const INVOICE_DRAFT = 'draft';

    public const INVOICE_ISSUE = 'issue';

    public const INVOICE_ISSUE_EMAIL = 'issue_email';

    public const INVOICE_METHODS = [self::INVOICE_DRAFT, self::INVOICE_ISSUE, self::INVOICE_ISSUE_EMAIL];

    /** Its payments are recorded against each of its invoices: a payment gateway's saved payment methods are still to come (20.24). */
    public const COLLECT_MANUAL = 'manual';

    /** Made by hand on the Subscriptions page. */
    public const SOURCE_MANUAL = 'manual';

    /** Phase D1: made active from its trial - by hand, or as it ended. */
    public const SOURCE_TRIAL = 'trial';

    /** Doc 20 Phase I4a: bought at the storefront - made active as its online order was confirmed. */
    public const SOURCE_ORDER = 'order';

    /** Phase D1: how its trial-ending notice went - e-mailed, or not, its customer having no address. */
    public const NOTICE_EMAILED = 'emailed';

    public const NOTICE_NO_EMAIL = 'no_email';

    /** The workspace_sequences counter its numbers come from. */
    public const NUMBER_SEQUENCE = 'customer_subscription';

    /** Phase B2: its discount - a percentage of each period's charges that take one, or an amount off them. */
    public const PERCENT = 'percent';

    public const AMOUNT = 'amount';

    public const DISCOUNTS = [self::PERCENT, self::AMOUNT];

    protected $fillable = [
        'number',
        'contact_id',
        // Doc 20 Phase I2b: the quotation or sales order it was made from.
        'source_document_id',
        'opportunity_id',
        'ecommerce_order_id',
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
        'trial_end_date',
        'trial_auto_convert',
        'trial_charges',
        'proration',
        'interval_count',
        'interval_unit',
        'timing',
        'term_periods',
        'renewal',
        'renewal_price',
        'term_number',
        'term_sequence',
        'renews_on',
        'renewed_term',
        'renewed_by',
        'renewed_at',
        'renewal_confirmation',
        'renewal_notice_term',
        'renewal_notice',
        'renewal_notice_at',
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
        'agreed_at',
        'trial_started_at',
        'trial_started_by',
        'trial_notice',
        'trial_notice_at',
        'ended_at',
        'ended_by',
        'end_reason',
        'cancels_on',
        'dunning',
        'past_due_on',
        'cancel_when',
        'cancel_reason',
        'cancel_requested_by',
        'cancel_credit',
        'cancel_scheduled_by',
        'cancel_scheduled_at',
        'cancel_from_portal',
        'cancel_credit_note_id',
        'created_by',
        'updated_by',
    ];

    protected $attributes = [
        'status'             => self::DRAFT,
        'invoice_method'     => self::INVOICE_DRAFT,
        'payment_collection' => self::COLLECT_MANUAL,
        'discount_amount'    => '0.00',
        'amount'             => '0.00',
        'trial_auto_convert' => true,
        'trial_charges'      => CustomerPlan::TRIAL_CHARGES_AFTER,
        'proration'          => CustomerPlan::PRORATE_NONE,
        'renewal'            => CustomerPlan::RENEWAL_AUTOMATIC,
        'renewal_price'      => CustomerPlan::RENEWAL_PRICE_KEEP,
        'term_number'        => 1,
        'term_sequence'      => 0,
    ];

    protected $casts = [
        'plan_version'      => 'integer',
        'interval_count'    => 'integer',
        'term_periods'      => 'integer',
        'term_number'       => 'integer',
        'term_sequence'     => 'integer',
        'renews_on'         => 'date:Y-m-d',
        'renewed_term'      => 'integer',
        'renewed_at'        => 'datetime',
        'renewal_notice_term' => 'integer',
        'renewal_notice_at' => 'datetime',
        'payment_terms'     => 'integer',
        'billing_address'   => 'array',
        'discount_value'    => 'decimal:2',
        'discount_amount'   => 'decimal:2',
        'amount'            => 'decimal:2',
        'start_date'        => 'date:Y-m-d',
        'anchor_date'       => 'date:Y-m-d',
        'trial_end_date'    => 'date:Y-m-d',
        'trial_auto_convert' => 'boolean',
        'agreed_at'         => 'datetime',
        'trial_started_at'  => 'datetime',
        'trial_notice_at'   => 'datetime',
        'ended_at'          => 'datetime',
        'cancels_on'        => 'date:Y-m-d',
        'past_due_on'       => 'date:Y-m-d',
        'cancel_credit'     => 'boolean',
        'cancel_scheduled_at' => 'datetime',
        'cancel_from_portal' => 'boolean',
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

    /** Doc 20 Phase I4a: the online order it was bought in - none: not bought at the storefront. */
    public function ecommerceOrder(): BelongsTo
    {
        return $this->belongsTo(EcommerceOrder::class, 'ecommerce_order_id');
    }

    /** Doc 20 Phase I3: the CRM opportunity it was made from - won, or its quotation's or sales order's - none: made on its own. */
    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(CrmOpportunity::class, 'opportunity_id');
    }

    /** Doc 20 Phase I2b: the quotation or sales order it was made from - none: made on its own. */
    public function sourceDocument(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class, 'source_document_id');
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

    /** Phase D1: who started its trial. */
    public function trialStarter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'trial_started_by');
    }

    /** Phase E2a: its pauses, the latest first - its pause history (20.20). */
    public function pauses(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionPause::class)->orderByDesc('paused_on')->orderByDesc('id');
    }

    /** Phase E2a: the pause it is in - none once resumed. */
    public function pause(): HasOne
    {
        return $this->hasOne(CustomerSubscriptionPause::class)->whereNull('resumed_on')->latest('id');
    }

    /** Phase E2a: its pauses whose billing was stopped - (E2c) prorated as it resumed too - a period beginning inside one is never billed. */
    public function stoppedPauses(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionPause::class)->whereIn('billing', CustomerSubscriptionPause::STOPPING)->orderBy('id');
    }

    /**
     * Phase E2b: each re-anchoring of its billing - a pause that extended its
     * term, as it resumed - the earliest first: its periods are worked out
     * from the latest that reaches them (CustomerSubscriptionSchedule).
     */
    public function anchors(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionPause::class)->whereNotNull('anchor_on')->orderBy('id');
    }

    /**
     * Phase E3b: each re-anchoring of its billing by a plan change to a plan
     * billed at another interval or timing, the earliest first - its periods
     * from it at the new plan's (CustomerSubscriptionSchedule).
     */
    public function planAnchors(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionChange::class)
            ->where('kind', CustomerSubscriptionChange::KIND_PLAN)
            ->whereNotNull('anchor_on')
            ->orderBy('anchor_sequence')
            ->orderBy('id');
    }

    /** Phase E1: who scheduled its cancellation. */
    public function cancelScheduler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancel_scheduled_by');
    }

    /** Phase E1: the credit note of its unused days, as it was cancelled. */
    public function cancelCreditNote(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class, 'cancel_credit_note_id');
    }

    /** Phase D1: who cancelled it - none for the schedule, which expires a trial. */
    public function ender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }

    /** Phase E4b: who confirmed its next term by hand. */
    public function renewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'renewed_by');
    }

    /** Phase D1: its history, the latest first. */
    public function events(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionEvent::class)->orderByDesc('id');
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

    /** Doc 20 Phase H3: its confirmation e-mailed, newest first. */
    public function emails(): MorphMany
    {
        return $this->morphMany(DocumentEmail::class, 'emailable')->latest('id');
    }

    /** Its lines, then its add-ons. */
    public function allLines(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionLine::class)->orderBy('is_addon')->orderBy('position')->orderBy('id');
    }

    /** Phase D2b: its quantities and add-ons changed, the latest first. */
    public function changes(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionChange::class)->orderByDesc('number');
    }

    /** Phase E4a: its change waiting for its day - one at most. */
    public function waitingChange(): HasOne
    {
        return $this->hasOne(CustomerSubscriptionChange::class)->where('status', CustomerSubscriptionChange::SCHEDULED);
    }

    /** Phase C1: its billing periods that have come to be invoiced, the latest first. */
    public function periods(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionPeriod::class)->orderByDesc('sequence')->orderByDesc('id');
    }

    /** Phase F1: its usage of the metrics it meters, as recorded. */
    public function usageRecords(): HasMany
    {
        return $this->hasMany(CustomerUsageRecord::class);
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function isTrialing(): bool
    {
        return $this->status === self::TRIALING;
    }

    /**
     * Kept by its schedule: active, or active until its cancellation (Phase
     * E1) - or (Phase E2a) paused: its periods invoiced as before while its
     * billing continues, kept as not billed while it is stopped.
     */
    public function onSchedule(): bool
    {
        return in_array($this->status, [self::ACTIVE, self::CANCELLATION_SCHEDULED, self::PAUSED], true);
    }

    public function isPaused(): bool
    {
        return $this->status === self::PAUSED;
    }

    public function isCancelling(): bool
    {
        return $this->status === self::CANCELLATION_SCHEDULED;
    }

    /** Phase E4b: whether it has a term - none: it runs until it is cancelled. */
    public function hasTerm(): bool
    {
        return $this->term_periods !== null;
    }

    /** Phase E4b: whether a new term begins as its current one ends - by itself, or confirmed by hand. */
    public function renews(): bool
    {
        return $this->renewal === CustomerPlan::RENEWAL_AUTOMATIC || $this->renewed_term === $this->term_number;
    }

    /** Phase D1: Expired or Cancelled - kept as it ended, billed no more. */
    public function hasEnded(): bool
    {
        return in_array($this->status, [self::EXPIRED, self::CANCELLED], true);
    }
}
