<?php

namespace App\Models\User;

use App\Enums\SalesDocumentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A billing period of a customer's subscription that has come to be
 * invoiced (Doc 20 sections 20.12 and 20.13 - Phase C1): its days, the day
 * its schedule invoices it, and the invoice made for it. One a period - its
 * sequence is its number from 0, its billing reference "SUB-00001/1" - so
 * the schedule, run again or retried, never makes a second invoice for it.
 *
 * Invoiced: its invoice made - a draft for review, issued, or issued and
 * e-mailed (sent_as) - on the business's day invoiced_on, late when after
 * its day (a missed period). Its invoice gone - a deleted draft - or void,
 * it is made again only by someone who may generate invoices. Failed: its
 * invoice could not be made (its note says why), and nothing of it was
 * kept; the schedule tries it again each hour. Nothing: it had nothing to
 * bill - its lines are all billed by their usage (Phase F).
 *
 * Phase D1: a trial's one-time charges invoiced as it starts are a row of
 * their own (kind setup): no number, its reference "SUB-00001/Setup", its days
 * the trial's, its invoice made as its periods' are, and again the same way.
 *
 * Phase D2a: under a policy that charges them at once, the days from a
 * subscription's start, or its trial's end, to its anchor are a row of their
 * own too (kind partial): no number, its reference "SUB-00001/Partial", billed
 * on their first day by the schedule, as a period is, before its first.
 *
 * Phase D2b: a change's charges invoiced at once are a row of their own
 * (kind change): no number, its reference "SUB-00001/Change 1" (its change's
 * number), its days the change's of its period, invoiced again the same way.
 *
 * Phase E2a: Paused - a period that began while its subscription was paused,
 * its billing stopped (20.20): kept as not billed, with no invoice, so its
 * schedule goes on after it. It is never invoiced, again or by hand.
 *
 * Phase E2c: the rest of a period begun while its subscription was paused,
 * charged at once as it resumed under a prorated adjustment, is a row of its
 * own (kind resume): no number, its reference "SUB-00001/Resumed", its days
 * those charged, invoiced again the same way.
 *
 * Phase E4a (20.19): the plan and version its subscription was on as it was
 * kept - the ones it was billed on (customer_plan_id, plan_version).
 *
 * Phase F2 (20.23): the days whose usage its invoice bills (usage_from,
 * usage_until) - its subscription's periods ended by its billing day, not
 * billed before - and, a billing period's, its metered lines as it was
 * invoiced (usage_lines), which its own days' usage is billed by. An ended
 * subscription's last usage is a row of its own (kind usage): no number,
 * its reference "SUB-00001/Usage", its days those it bills, invoiced again
 * the same way.
 */
class CustomerSubscriptionPeriod extends Model
{
    public const INVOICED = 'invoiced';

    public const FAILED = 'failed';

    /** Nothing to bill: its lines are all billed by their usage (Phase F). */
    public const NOTHING = 'nothing';

    /** Phase E2a: begun while its subscription was paused, its billing stopped - kept as not billed. */
    public const PAUSED = 'paused';

    public const STATUSES = [self::INVOICED, self::FAILED, self::NOTHING, self::PAUSED];

    /** How its invoice went out. */
    public const SENT_DRAFT = 'draft';

    public const SENT_ISSUED = 'issued';

    public const SENT_EMAILED = 'emailed';

    /** Phase D1: a billing period, or a trial's one-time charges invoiced as it starts. */
    public const PERIOD = 'period';

    public const SETUP = 'setup';

    /** Phase D2a: the days before its anchor, prorated on an invoice of their own. */
    public const PARTIAL = 'partial';

    /** Phase D2b: a change's charges, invoiced at once on an invoice of their own. */
    public const CHANGE = 'change';

    /** Phase E2c: the rest of a period begun while it was paused, charged at once as it resumed. */
    public const RESUME = 'resume';

    /** Phase F2: an ended subscription's last usage, billed on an invoice of its own. */
    public const USAGE = 'usage';

    protected $fillable = [
        'customer_subscription_id',
        'kind',
        'customer_plan_id',
        'plan_version',
        'sequence',
        'starts_on',
        'ends_on',
        'bill_on',
        'usage_from',
        'usage_until',
        'usage_lines',
        'status',
        'sales_document_id',
        'invoiced_on',
        'late',
        'sent_as',
        'note',
        'attempts',
        'made_by',
    ];

    protected $attributes = [
        'kind'     => self::PERIOD,
        'late'     => false,
        'attempts' => 0,
    ];

    protected $casts = [
        'sequence'          => 'integer',
        'plan_version'      => 'integer',
        'starts_on'         => 'date:Y-m-d',
        'ends_on'           => 'date:Y-m-d',
        'bill_on'           => 'date:Y-m-d',
        'usage_from'        => 'date:Y-m-d',
        'usage_until'       => 'date:Y-m-d',
        'usage_lines'       => 'array',
        'sales_document_id' => 'integer',
        'invoiced_on'       => 'date:Y-m-d',
        'late'              => 'boolean',
        'attempts'          => 'integer',
    ];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(CustomerSubscription::class, 'customer_subscription_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class, 'sales_document_id');
    }

    /** Phase E4a: the plan it was billed on - at its plan_version. */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(CustomerPlan::class, 'customer_plan_id');
    }

    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'made_by');
    }

    /** Phase D2b: the changes whose charges its invoice billed - a change's own row, its one change. */
    public function billedChanges(): HasMany
    {
        return $this->hasMany(CustomerSubscriptionChange::class, 'billed_period_id')->orderBy('number');
    }

    /** The invoice lines that bill it - its invoice's, or a voided one's. */
    public function invoiceLines(): HasMany
    {
        return $this->hasMany(SalesDocumentLine::class, 'customer_subscription_period_id');
    }

    /** "SUB-00001/3": its subscription's number and its own, from 1 - "SUB-00001/Setup" for a trial's one-time charges, "SUB-00001/Partial" for the days before its anchor. */
    public function reference(): string
    {
        return "{$this->subscription?->number}/{$this->label()}";
    }

    /** "3", its number from 1 - or "Setup", or "Partial". */
    public function label(): string
    {
        return match ($this->kind) {
            self::SETUP   => 'Setup',
            self::PARTIAL => 'Partial',
            self::CHANGE  => 'Change '.$this->billedChanges->first()?->number,
            self::RESUME  => 'Resumed',
            self::USAGE   => 'Usage',
            default       => (string) ($this->sequence + 1),
        };
    }

    /** A billing period of its schedule's, numbered - not a setup's or partial days' row. */
    public function isPeriod(): bool
    {
        return $this->kind === self::PERIOD;
    }

    public function isSetup(): bool
    {
        return $this->kind === self::SETUP;
    }

    public function isPartial(): bool
    {
        return $this->kind === self::PARTIAL;
    }

    public function isChange(): bool
    {
        return $this->kind === self::CHANGE;
    }

    public function isResume(): bool
    {
        return $this->kind === self::RESUME;
    }

    /** Phase F2: an ended subscription's last usage, on an invoice of its own. */
    public function isUsage(): bool
    {
        return $this->kind === self::USAGE;
    }

    /**
     * Phase F2: whether what it billed stands - nothing to bill, or its
     * invoice there and not void. A deleted draft or a voided invoice billed
     * nothing that stands: it is billed again as it is invoiced again.
     */
    public function stands(): bool
    {
        return $this->status === self::NOTHING
            || ($this->status === self::INVOICED && $this->invoice !== null && $this->invoice->status !== SalesDocumentStatus::Void);
    }

    /** Phase F2: the usage its invoice billed. */
    public function usageRecords(): HasMany
    {
        return $this->hasMany(CustomerUsageRecord::class, 'billed_period_id');
    }
}
