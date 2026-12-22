<?php

namespace App\Models\User;

use App\Models\Concerns\AtLocation;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Doc 21 Phase I1a: a contact asked for feedback by e-mail (21.29) - under a
 * template, about one of their sales, deliveries, items or subscriptions, or
 * the business in general. Queued until its e-mail goes; then sent, and
 * answered once through its link while the template's days last; or not sent,
 * saying why; or cancelled. Expired is never stored: a sent one whose days
 * are over reads so. Its link's token is kept only hashed. One answered
 * without a name says only that it was answered, not when.
 *
 * Phase I2a: one a journey's step asked names the contact's time in it, and
 * no one as its asker.
 */
class FeedbackRequest extends Model
{
    use AtLocation;

    public const QUEUED = 'queued';

    public const SENT = 'sent';

    public const ANSWERED = 'answered';

    public const NOT_SENT = 'not_sent';

    public const CANCELLED = 'cancelled';

    /** Read from expires_at, never stored. */
    public const EXPIRED = 'expired';

    /** What a list may be narrowed to, in the order they come about. */
    public const STATUSES = [self::QUEUED, self::SENT, self::ANSWERED, self::EXPIRED, self::NOT_SENT, self::CANCELLED];

    public const SALE = 'sale';

    public const DELIVERY = 'delivery';

    public const PRODUCT = 'product';

    public const SERVICE = 'service';

    public const SUBSCRIPTION = 'subscription';

    public const BUSINESS = 'business';

    /** What feedback can be about (21.29), by name. A support case comes with Helpdesk. */
    public const ABOUT = [
        self::SALE         => 'Sale',
        self::DELIVERY     => 'Delivery',
        self::PRODUCT      => 'Product',
        self::SERVICE      => 'Service',
        self::SUBSCRIPTION => 'Subscription',
        self::BUSINESS     => 'The Business',
    ];

    /** The record each may name. */
    public const SUBJECTS = [
        self::SALE         => ['invoice', 'online_order'],
        self::DELIVERY     => ['delivery', 'shipment'],
        self::PRODUCT      => ['item'],
        self::SERVICE      => ['item'],
        self::SUBSCRIPTION => ['subscription'],
        self::BUSINESS     => [],
    ];

    /** Phase I2a: asked by a journey's step. */
    public const SOURCE_JOURNEY = 'journey';

    /** The most times a request goes. */
    public const MAX_SENDS = 3;

    /** The hours before it goes again. */
    public const AGAIN_AFTER = 24;

    /** The longest reason kept. */
    public const MAX_REASON = 255;

    public const MAX_LABEL = 200;

    protected $fillable = [
        'workspace_id',
        'template_id',
        'contact_id',
        'address',
        'about',
        'subject_type',
        'subject_id',
        'subject_label',
        'location_id',
        'status',
        'reason',
        'token_hash',
        'sends',
        'sent_at',
        'expires_at',
        'answered_at',
        'cancelled_at',
        'source',
        'journey_enrolment_id',
        'created_by',
    ];

    protected $casts = [
        'workspace_id'         => 'integer',
        'template_id'          => 'integer',
        'contact_id'           => 'integer',
        'subject_id'           => 'integer',
        'location_id'          => 'integer',
        'sends'                => 'integer',
        'sent_at'              => 'datetime',
        'expires_at'           => 'datetime',
        'answered_at'          => 'datetime',
        'cancelled_at'         => 'datetime',
        'journey_enrolment_id' => 'integer',
        'created_by'           => 'integer',
    ];

    /** Its link's token, kept only as a hash, is never shown. */
    protected $hidden = ['token_hash'];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(FeedbackTemplate::class, 'template_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Phase I2a: the contact's time in the journey whose step asked them. */
    public function enrolment(): BelongsTo
    {
        return $this->belongsTo(MarketingJourneyEnrolment::class, 'journey_enrolment_id');
    }

    /** Its status as it reads now: a sent one whose days are over, Expired. */
    public function shownStatus(): string
    {
        return $this->status === self::SENT && $this->expires_at?->isPast() ? self::EXPIRED : $this->status;
    }

    /** Whether its link still takes an answer: sent - or on its way again - its days not over. */
    public function takesAnswer(): bool
    {
        return in_array($this->status, [self::QUEUED, self::SENT], true) && $this->expires_at !== null && ! $this->expires_at->isPast();
    }

    /** Whether it may be sent again: one that did not go, that nobody answered yet, or whose days are over - up to MAX_SENDS times. */
    public function canSendAgain(): bool
    {
        return in_array($this->status, [self::SENT, self::NOT_SENT], true) && $this->sends < self::MAX_SENDS;
    }

    /** When a sent one may go again at the soonest. */
    public function againFrom(): ?CarbonInterface
    {
        return $this->status === self::SENT ? $this->sent_at?->copy()->addHours(self::AGAIN_AFTER) : null;
    }

    /** Whether it may be cancelled: not answered, nor out of reach already. */
    public function canCancel(): bool
    {
        return in_array($this->shownStatus(), [self::QUEUED, self::SENT], true);
    }

    /** What it is about, in a sentence: "invoice INV-00012 of 3 Dec 2026", "Ceramic Mug" - or $business, for no record. */
    public function subjectInWords(string $business = 'the business'): string
    {
        // An item keeps its name's capitals.
        return $this->subject_label === null ? $business : ($this->subject_type === 'item' ? $this->subject_label : lcfirst($this->subject_label));
    }
}
