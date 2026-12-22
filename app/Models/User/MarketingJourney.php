<?php

namespace App\Models\User;

use App\Models\Concerns\AtLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Doc 21 Phase E1: an engagement journey (21.19). Its trigger enters a
 * contact - once for each event - and its steps, in order, take them
 * through: e-mails, waits and simple conditions. They leave it at its end,
 * on unsubscribing, or once they meet its exit condition. A draft changes;
 * active, it enters and moves contacts on; paused, neither; completed, it
 * enters none, while those in it finish; archived, it is kept, read only.
 *
 * Phase E3a: triggers from other apps - eCommerce's Abandoned Cart,
 * Subscriptions' Trial Ending and Renewal - each kept on what its event was
 * about (an enrolment's subject_id), and waiting while its app is off.
 *
 * Phase I2a: the trigger Customer Feedback Request - a request for feedback
 * that reached its customer, whom the journey reminds or thanks - and the
 * exit condition of giving the feedback asked for.
 */
class MarketingJourney extends Model
{
    use AtLocation;

    public const MAX_NAME = 100;

    public const MAX_NOTES = 2000;

    /** The most steps a journey has. */
    public const MAX_STEPS = 20;

    /** The most days No Purchase waits for. */
    public const MAX_TRIGGER_DAYS = 730;

    /** Phase E3a: the most days before a trial's end or a renewal that their triggers enter a contact. */
    public const MAX_DAYS_BEFORE = 90;

    public const DRAFT = 'draft';

    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    public const COMPLETED = 'completed';

    public const ARCHIVED = 'archived';

    public const STATUSES = [self::DRAFT, self::ACTIVE, self::PAUSED, self::COMPLETED, self::ARCHIVED];

    public const STATUS_NAMES = [
        self::DRAFT     => 'Draft',
        self::ACTIVE    => 'Active',
        self::PAUSED    => 'Paused',
        self::COMPLETED => 'Completed',
        self::ARCHIVED  => 'Archived',
    ];

    /** Those whose contacts move on: a completed journey's finish it. */
    public const RUNNING = [self::ACTIVE, self::COMPLETED];

    public const NEW_CONTACT = 'new_contact';

    public const FIRST_PURCHASE = 'first_purchase';

    public const COMPLETED_PURCHASE = 'completed_purchase';

    public const BIRTHDAY = 'birthday';

    public const NO_PURCHASE = 'no_purchase';

    /** Phase E3a: a cart left at the business's storefront - eCommerce's. */
    public const ABANDONED_CART = 'abandoned_cart';

    /** Phase E3a: a subscription's trial ending so many days on - Subscriptions'. */
    public const TRIAL_ENDING = 'trial_ending';

    /** Phase E3a: a subscription's term renewing so many days on - Subscriptions'. */
    public const SUBSCRIPTION_RENEWAL = 'subscription_renewal';

    /** Doc 21 Phase F3a: a loyalty member moved to a tier, up or down - Loyalty's. */
    public const LOYALTY_TIER_CHANGE = 'loyalty_tier_change';

    /** Doc 21 Phase I2a: a request for feedback that reached a customer - asked by hand, or by another journey. */
    public const FEEDBACK_REQUEST = 'feedback_request';

    /** Its triggers, as 21.19 names them. */
    public const TRIGGERS = [
        self::NEW_CONTACT          => 'New Contact',
        self::FIRST_PURCHASE       => 'First Purchase',
        self::COMPLETED_PURCHASE   => 'Completed Purchase',
        self::BIRTHDAY             => 'Customer Birthday',
        self::NO_PURCHASE          => 'No Purchase for a While',
        self::ABANDONED_CART       => 'Abandoned Cart',
        self::TRIAL_ENDING         => 'Subscription Trial Ending',
        self::SUBSCRIPTION_RENEWAL => 'Subscription Renewal',
        self::LOYALTY_TIER_CHANGE  => 'Loyalty Tier Change',
        self::FEEDBACK_REQUEST     => 'Customer Feedback Request',
    ];

    /** The app each trigger of another app's needs on: without it, no one enters, and those in it wait. */
    public const TRIGGER_APPS = [
        self::ABANDONED_CART       => 'ecommerce',
        self::TRIAL_ENDING         => 'subscriptions',
        self::SUBSCRIPTION_RENEWAL => 'subscriptions',
        self::LOYALTY_TIER_CHANGE  => 'loyalty',
    ];

    /** Those apps' names, as the Apps Center shows them. */
    public const APP_NAMES = ['ecommerce' => 'eCommerce', 'subscriptions' => 'Subscriptions', 'loyalty' => 'Loyalty'];

    /** The triggers counting days before what they are about. */
    public const DAYS_BEFORE = [self::TRIAL_ENDING, self::SUBSCRIPTION_RENEWAL];

    /** Its exit condition: they leave once they buy. */
    public const EXIT_PURCHASE = 'purchase';

    /** Phase I2a: or once they give the feedback asked for. */
    public const EXIT_FEEDBACK = 'feedback';

    public const EXIT_CONDITIONS = [self::EXIT_PURCHASE => 'Makes a Purchase', self::EXIT_FEEDBACK => 'Gives the Feedback Asked For'];

    protected $fillable = [
        'workspace_id',
        'name',
        'location_id',
        'trigger',
        'trigger_days',
        'allow_reentry',
        'exit_condition',
        'status',
        'checked_until',
        'ended_at',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'location_id'    => 'integer',
        'trigger_days'   => 'integer',
        'allow_reentry'  => 'boolean',
        'checked_until'  => 'datetime',
        'ended_at'       => 'datetime',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function steps(): HasMany
    {
        return $this->hasMany(MarketingJourneyStep::class, 'journey_id')->orderBy('position');
    }

    public function enrolments(): HasMany
    {
        return $this->hasMany(MarketingJourneyEnrolment::class, 'journey_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Phase E3a: the app its trigger is another app's of, if it is. */
    public function triggerApp(): ?string
    {
        return self::TRIGGER_APPS[$this->trigger] ?? null;
    }

    /** Phase E3a: whether trigger $trigger counts days - without a purchase, or before what it is about. */
    public static function countsDays(?string $trigger): bool
    {
        return $trigger === self::NO_PURCHASE || in_array($trigger, self::DAYS_BEFORE, true);
    }

    /** Phase I2a: whether its Ask for Feedback steps send the request that entered a contact again, rather than ask anew. */
    public function reminds(): bool
    {
        return $this->trigger === self::FEEDBACK_REQUEST;
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }
}
