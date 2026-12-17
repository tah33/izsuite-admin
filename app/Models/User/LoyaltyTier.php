<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A loyalty programme's tier (Doc 21 Phase F3a, 21.25): its level - 1 the
 * first - its name, what qualifies a member for it and over how long, the
 * multiplier on a sale's points, how it is reached and lost, its benefits,
 * and whether it is active. A member holds the highest active tier they
 * qualify for; one set by a user is kept until a user changes it or they
 * qualify for a higher one.
 */
class LoyaltyTier extends Model
{
    /** Its eligible spending, in the base currency: the sales that earned points, from the day those were made available, less what was taken back. */
    public const SPENDING = 'spending';

    /** The points made available: by sales, for joining and birthdays - not adjustments - less those taken back. */
    public const POINTS = 'points';

    /** The sales that earned points, counted once each from the day those were made available, not those taken back in full. */
    public const PURCHASES = 'purchases';

    /** Their customer subscriptions running - active, or cancelling at the end of their term. */
    public const SUBSCRIPTION = 'subscription';

    /** Approved custom criteria: set by a user, with a reason. */
    public const CUSTOM = 'custom';

    public const BASES = [
        self::SPENDING     => 'Eligible Spending',
        self::POINTS       => 'Points Earned',
        self::PURCHASES    => 'Number of Purchases',
        self::SUBSCRIPTION => 'Subscription',
        self::CUSTOM       => 'Approved by a User',
    ];

    /** Reached as soon as they qualify - at a sale's points made available, on joining and at the daily review. */
    public const AT_ONCE = 'immediate';

    /** Reached at the first review of a month. */
    public const MONTHLY = 'monthly';

    public const UPGRADES = [self::AT_ONCE => 'As Soon as They Qualify', self::MONTHLY => 'At the Start of Each Month'];

    /** Lost at the daily review once they no longer qualify and its grace has passed. */
    public const AT_REVIEW = 'review';

    /** Kept once reached. */
    public const NEVER = 'never';

    public const DOWNGRADES = [self::AT_REVIEW => 'When They No Longer Qualify, After the Grace Period', self::NEVER => 'Never'];

    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const STATUSES = [self::ACTIVE, self::INACTIVE];

    public const MAX_LEVEL = 10;

    public const MAX_NAME = 50;

    public const MAX_THRESHOLD = 1000000000;

    public const MAX_PERIOD_MONTHS = 36;

    public const MAX_MULTIPLIER = 10;

    public const MAX_GRACE_DAYS = 365;

    public const MAX_BENEFITS = 2000;

    protected $fillable = [
        'workspace_id',
        'programme_id',
        'level',
        'name',
        'basis',
        'threshold',
        'period_months',
        'multiplier',
        'upgrade',
        'downgrade',
        'grace_days',
        'benefits',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $attributes = [
        'multiplier' => '1.00',
        'upgrade'    => self::AT_ONCE,
        'downgrade'  => self::AT_REVIEW,
        'grace_days' => 0,
        'status'     => self::ACTIVE,
    ];

    protected $casts = [
        'level'         => 'integer',
        'threshold'     => 'decimal:2',
        'period_months' => 'integer',
        'multiplier'    => 'decimal:2',
        'grace_days'    => 'integer',
    ];

    public function programme(): BelongsTo
    {
        return $this->belongsTo(LoyaltyProgramme::class, 'programme_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(LoyaltyMembership::class, 'tier_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    /** Whether it is reached by measure - not only by a user's approval. */
    public function isMeasured(): bool
    {
        return $this->basis !== self::CUSTOM;
    }
}
