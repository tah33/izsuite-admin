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

    /**
     * Its triggers, as 21.19 names them. Abandoned Cart and the subscription
     * triggers come with Phase E3; Loyalty Tier Change with Loyalty (Phase
     * F); Customer Feedback Request with Feedback.
     */
    public const TRIGGERS = [
        self::NEW_CONTACT        => 'New Contact',
        self::FIRST_PURCHASE     => 'First Purchase',
        self::COMPLETED_PURCHASE => 'Completed Purchase',
        self::BIRTHDAY           => 'Customer Birthday',
        self::NO_PURCHASE        => 'No Purchase for a While',
    ];

    /** Its exit condition: they leave once they buy. */
    public const EXIT_PURCHASE = 'purchase';

    public const EXIT_CONDITIONS = [self::EXIT_PURCHASE => 'Makes a Purchase'];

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

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }
}
