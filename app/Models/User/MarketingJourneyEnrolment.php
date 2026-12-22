<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Doc 21 Phase E1: a contact's time through a journey (21.19), from the
 * event that entered them - which enters them once - to its end, or to
 * leaving it: the step they are at, and when it is taken.
 *
 * Phase E3a: what its event was about, for a trigger of another app's - the
 * cart, or the subscription (subject_id) - which, once gone, takes them out.
 *
 * Phase G4c: the code a coupon step gave them last (coupon_id), which the
 * journey's later e-mails show.
 *
 * Doc 21 Phase I2a: for Customer Feedback Request, subject_id is the request
 * that entered them; one a step of the journey asks names the enrolment.
 */
class MarketingJourneyEnrolment extends Model
{
    public const ACTIVE = 'active';

    public const COMPLETED = 'completed';

    public const EXITED = 'exited';

    public const STATUSES = [self::ACTIVE, self::COMPLETED, self::EXITED];

    public const STATUS_NAMES = [self::ACTIVE => 'In Progress', self::COMPLETED => 'Completed', self::EXITED => 'Left'];

    public const UNSUBSCRIBED = 'unsubscribed';

    public const SUPPRESSED = 'suppressed';

    public const EXIT_CONDITION = 'exit_condition';

    public const CONDITION_NOT_MET = 'condition_not_met';

    public const CONTACT_REMOVED = 'contact_removed';

    public const JOURNEY_ARCHIVED = 'journey_archived';

    /** Phase E3a: their cart became an order. */
    public const CART_ORDERED = 'cart_ordered';

    /** Phase E3a: their cart expired - or is gone. */
    public const CART_EXPIRED = 'cart_expired';

    /** Phase E3a: their subscription ended, or its cancellation is scheduled. */
    public const SUBSCRIPTION_ENDED = 'subscription_ended';

    /** Doc 21 Phase I2a: the request for feedback that entered them was cancelled, or its days were over unanswered. */
    public const FEEDBACK_CLOSED = 'feedback_closed';

    /** Why they left it. */
    public const EXIT_REASONS = [
        self::UNSUBSCRIBED       => 'Unsubscribed',
        self::SUPPRESSED         => 'On the suppression list',
        self::EXIT_CONDITION     => 'Met the exit condition',
        self::CONDITION_NOT_MET  => 'Did not meet a condition',
        self::CONTACT_REMOVED    => 'Contact deleted, merged or deactivated',
        self::JOURNEY_ARCHIVED   => 'The journey was archived',
        self::CART_ORDERED       => 'Ordered their cart',
        self::CART_EXPIRED       => 'Their cart expired',
        self::SUBSCRIPTION_ENDED => 'Their subscription ended',
        self::FEEDBACK_CLOSED    => 'The request for feedback was cancelled, or its days were over',
    ];

    /** How many due enrolments one run of a journey takes on. */
    public const BATCH = 200;

    protected $fillable = [
        'workspace_id',
        'journey_id',
        'contact_id',
        'event_key',
        'subject_id',
        'coupon_id',
        'position',
        'next_run_at',
        'status',
        'exit_reason',
        'entered_at',
        'finished_at',
    ];

    protected $casts = [
        'journey_id'  => 'integer',
        'contact_id'  => 'integer',
        'subject_id'  => 'integer',
        'coupon_id'   => 'integer',
        'position'    => 'integer',
        'next_run_at' => 'datetime',
        'entered_at'  => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function journey(): BelongsTo
    {
        return $this->belongsTo(MarketingJourney::class, 'journey_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCoupon::class, 'coupon_id');
    }
}
