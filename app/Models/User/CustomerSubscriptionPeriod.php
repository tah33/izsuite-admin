<?php

namespace App\Models\User;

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
 */
class CustomerSubscriptionPeriod extends Model
{
    public const INVOICED = 'invoiced';

    public const FAILED = 'failed';

    /** Nothing to bill: its lines are all billed by their usage (Phase F). */
    public const NOTHING = 'nothing';

    public const STATUSES = [self::INVOICED, self::FAILED, self::NOTHING];

    /** How its invoice went out. */
    public const SENT_DRAFT = 'draft';

    public const SENT_ISSUED = 'issued';

    public const SENT_EMAILED = 'emailed';

    /** Phase D1: a billing period, or a trial's one-time charges invoiced as it starts. */
    public const PERIOD = 'period';

    public const SETUP = 'setup';

    protected $fillable = [
        'customer_subscription_id',
        'kind',
        'sequence',
        'starts_on',
        'ends_on',
        'bill_on',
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
        'starts_on'         => 'date:Y-m-d',
        'ends_on'           => 'date:Y-m-d',
        'bill_on'           => 'date:Y-m-d',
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

    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'made_by');
    }

    /** The invoice lines that bill it - its invoice's, or a voided one's. */
    public function invoiceLines(): HasMany
    {
        return $this->hasMany(SalesDocumentLine::class, 'customer_subscription_period_id');
    }

    /** "SUB-00001/3": its subscription's number and its own, from 1 - "SUB-00001/Setup" for a trial's one-time charges. */
    public function reference(): string
    {
        return "{$this->subscription?->number}/{$this->label()}";
    }

    /** "3", its number from 1 - or "Setup". */
    public function label(): string
    {
        return $this->isSetup() ? 'Setup' : (string) ($this->sequence + 1);
    }

    public function isSetup(): bool
    {
        return $this->kind === self::SETUP;
    }
}
