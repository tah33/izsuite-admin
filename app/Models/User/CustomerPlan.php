<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A subscription plan a business sells to its customers (Doc 20 sections
 * 20.5 to 20.8 - Phases A1 and A2): a code unique in the business, a name and
 * public description, a currency, a billing interval - so many days, weeks,
 * months or years (20.6) - billed in advance or in arrears, payment terms,
 * notes and terms, its lines (CustomerPlanLine) - items at a fixed price each
 * period, at a price per unit of the subscription's quantity, priced by
 * graduated or volume tiers, or metered by usage - and its add-ons, the
 * extras a customer may take. Its billing model follows from its lines: their
 * one model, or Hybrid when they mix (20.7). Its amount is what one period
 * comes to, its lines at their starting quantities, before tax - usage and
 * add-ons aside.
 *
 * Phase D1: its one-time lines - a setup, activation or installation fee, an
 * initial product charge or another one-time charge (20.16) - are charged
 * once, never in its amount or billing model: their total is its one-time
 * amount. Its trial (20.15): so many days (none: no trial), whether a
 * subscription is made active as its trial ends when the customer agreed to
 * be billed, and whether a trial's one-time charges are invoiced as it
 * starts, on an invoice of their own, or with the first invoice after it.
 *
 * Phase D2a: its proration policy (20.17) - how a subscription on it is
 * billed for a change partway through a billing period, so far its start:
 * not at all, at once, on its next invoice, or from its next renewal.
 *
 * Draft, Active, Inactive or Archived: only an Active plan takes new
 * subscriptions, and making one Inactive or archiving it cancels none. Once a
 * plan has been active (activated_at) its changes are versioned
 * (CustomerPlanVersion), its currency stays, and it is never deleted.
 *
 * Apart from izSuite's own package plans (App\Models\Billing\Plan): a
 * business's customers never see those (20.2).
 */
class CustomerPlan extends Model
{
    public const DRAFT = 'draft';

    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const ARCHIVED = 'archived';

    public const STATUSES = [self::DRAFT, self::ACTIVE, self::INACTIVE, self::ARCHIVED];

    public const UNIT_DAY = 'day';

    public const UNIT_WEEK = 'week';

    public const UNIT_MONTH = 'month';

    public const UNIT_YEAR = 'year';

    /** Each unit with the most of it an interval may be. */
    public const UNITS = [self::UNIT_DAY => 366, self::UNIT_WEEK => 104, self::UNIT_MONTH => 60, self::UNIT_YEAR => 10];

    public const IN_ADVANCE = 'advance';

    public const IN_ARREARS = 'arrears';

    public const TIMINGS = [self::IN_ADVANCE, self::IN_ARREARS];

    public const FIXED = 'fixed';

    public const PER_UNIT = 'per_unit';

    public const GRADUATED = 'graduated';

    public const VOLUME = 'volume';

    public const METERED = 'metered';

    public const HYBRID = 'hybrid';

    /** Charged once: an add-on's only (CustomerPlanLine::ADDON_MODELS). */
    public const ONE_TIME = 'one_time';

    /** Phase D1: when a trial's one-time charges are invoiced - with the first invoice after it, or as it starts. */
    public const TRIAL_CHARGES_AFTER = 'after';

    public const TRIAL_CHARGES_START = 'start';

    public const TRIAL_CHARGES = [self::TRIAL_CHARGES_AFTER, self::TRIAL_CHARGES_START];

    /** The longest trial, in days. */
    public const MAX_TRIAL_DAYS = 365;

    /**
     * Phase D2a: its proration policy (20.17). None: no proration. Immediate:
     * charged or credited at once, on an invoice of its own. Next invoice:
     * the adjustment added to the next invoice. Next renewal: the change
     * applied from the next renewal, so nothing is prorated.
     */
    public const PRORATE_NONE = 'none';

    public const PRORATE_IMMEDIATE = 'immediate';

    public const PRORATE_NEXT_INVOICE = 'next_invoice';

    public const PRORATE_NEXT_RENEWAL = 'next_renewal';

    public const PRORATIONS = [self::PRORATE_NONE, self::PRORATE_IMMEDIATE, self::PRORATE_NEXT_INVOICE, self::PRORATE_NEXT_RENEWAL];

    /**
     * Phase E4b (20.21): as a term ends - with a term (term_periods) - a new
     * one begins by itself, once someone allowed to renew it says so, or it
     * expires unless renewed.
     */
    public const RENEWAL_AUTOMATIC = 'automatic';

    public const RENEWAL_MANUAL = 'manual';

    public const RENEWAL_FIXED_TERM = 'fixed_term';

    public const RENEWALS = [self::RENEWAL_AUTOMATIC, self::RENEWAL_MANUAL, self::RENEWAL_FIXED_TERM];

    public const RENEWAL_LABELS = [self::RENEWAL_AUTOMATIC => 'Automatic Renewal', self::RENEWAL_MANUAL => 'Manual Renewal', self::RENEWAL_FIXED_TERM => 'Fixed-Term Expiry'];

    /** Phase E4c: as a term renews, its price kept... */
    public const RENEWAL_PRICE_KEEP = 'keep';

    /** ...or its plan's current prices taken, where its plan's current version changes its prices alone. */
    public const RENEWAL_PRICE_CURRENT = 'current';

    public const RENEWAL_PRICES = [self::RENEWAL_PRICE_KEEP, self::RENEWAL_PRICE_CURRENT];

    public const RENEWAL_PRICE_LABELS = [self::RENEWAL_PRICE_KEEP => 'Keep Its Price', self::RENEWAL_PRICE_CURRENT => "Take the Plan's Current Prices"];

    /** Phase E4b: a term is up to this many billing periods. */
    public const MAX_TERM_PERIODS = 999;

    /** A plan's billing models; its lines' are all but Hybrid. */
    public const MODELS = [self::FIXED, self::PER_UNIT, self::GRADUATED, self::VOLUME, self::METERED, self::HYBRID];

    protected $fillable = [
        'code',
        'name',
        'description',
        'status',
        'billing_model',
        'currency',
        'interval_count',
        'interval_unit',
        'timing',
        'payment_terms',
        'notes',
        'trial_days',
        'trial_auto_convert',
        'trial_charges',
        'proration',
        'term_periods',
        'renewal',
        'renewal_price',
        'amount',
        'one_time_amount',
        'version',
        'activated_at',
        'created_by',
        'updated_by',
    ];

    protected $attributes = [
        'status'         => self::DRAFT,
        'billing_model'  => self::FIXED,
        'interval_count' => 1,
        'interval_unit'  => self::UNIT_MONTH,
        'timing'         => self::IN_ADVANCE,
        'amount'         => '0.00',
        'one_time_amount' => '0.00',
        'trial_days'     => 0,
        'trial_auto_convert' => true,
        'trial_charges'  => self::TRIAL_CHARGES_AFTER,
        'renewal'        => self::RENEWAL_AUTOMATIC,
        'renewal_price'  => self::RENEWAL_PRICE_KEEP,
        'proration'      => self::PRORATE_NONE,
        'version'        => 1,
    ];

    protected $casts = [
        'interval_count' => 'integer',
        'payment_terms'  => 'integer',
        'amount'         => 'decimal:2',
        'one_time_amount' => 'decimal:2',
        'trial_days'     => 'integer',
        'trial_auto_convert' => 'boolean',
        'term_periods'   => 'integer',
        'version'        => 'integer',
        'activated_at'   => 'datetime',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** What it bills (20.8), its add-ons aside. */
    public function lines(): HasMany
    {
        return $this->hasMany(CustomerPlanLine::class)->where('is_addon', false)->orderBy('position')->orderBy('id');
    }

    /** The extras a customer may take with it (20.8). */
    public function addons(): HasMany
    {
        return $this->hasMany(CustomerPlanLine::class)->where('is_addon', true)->orderBy('position')->orderBy('id');
    }

    /** Its lines, then its add-ons. */
    public function allLines(): HasMany
    {
        return $this->hasMany(CustomerPlanLine::class)->orderBy('is_addon')->orderBy('position')->orderBy('id');
    }

    /** Newest first. */
    public function versions(): HasMany
    {
        return $this->hasMany(CustomerPlanVersion::class)->orderByDesc('version');
    }

    /** Whether it has ever been active: then it is versioned, keeps its currency, and is archived rather than deleted. */
    public function hasBeenActive(): bool
    {
        return $this->activated_at !== null;
    }

    /** Its lines' one billing model - Fixed Price, Per-Unit Quantity, Graduated, Volume or Metered Usage - or Hybrid when they mix (20.7). */
    public static function modelOf(array $lineModels): string
    {
        $models = array_values(array_unique($lineModels));

        return count($models) === 1 ? $models[0] : self::HYBRID;
    }

    /** "Monthly", "Quarterly", "Every 2 weeks" (20.6). */
    public static function intervalLabel(int $count, string $unit): string
    {
        return match ("{$count} {$unit}") {
            '1 day'   => 'Daily',
            '1 week'  => 'Weekly',
            '1 month' => 'Monthly',
            '3 month' => 'Quarterly',
            '6 month' => 'Every six months',
            '1 year'  => 'Yearly',
            default   => "Every {$count} {$unit}s",
        };
    }

    /** Phase E4b: a term of $periods billing periods, every $count $unit - "12 months", "1 year", "26 weeks". */
    public static function termLabel(int $periods, int $count, string $unit): string
    {
        $total = $periods * $count;

        return "{$total} {$unit}".($total === 1 ? '' : 's');
    }

    /** Phase E3b: "monthly in advance", "every 2 weeks in arrears" - how it is billed, as a sentence goes on. */
    public static function billedLabel(int $count, string $unit, string $timing): string
    {
        return lcfirst(self::intervalLabel($count, $unit)).($timing === self::IN_ARREARS ? ' in arrears' : ' in advance');
    }
}
