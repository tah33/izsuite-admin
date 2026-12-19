<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Doc 21 Phase H3a: a referral programme (21.28) - what the referrer and the
 * new customer they refer are each given once a referral qualifies, what
 * qualifies it, its least purchase, waiting period and limits, its days and
 * its status. Stored a draft, active, paused or ended - one active at a
 * time; shown scheduled before its first day and over after its last.
 */
class LoyaltyReferralProgramme extends Model
{
    public const DRAFT = 'draft';

    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    public const ENDED = 'ended';

    public const STATUSES = [self::DRAFT, self::ACTIVE, self::PAUSED, self::ENDED];

    public const STATUS_NAMES = [self::DRAFT => 'a draft', self::ACTIVE => 'active', self::PAUSED => 'paused', self::ENDED => 'ended'];

    /** Where an active programme stands on a day, besides its stored statuses. */
    public const SCHEDULED = 'scheduled';

    public const OVER = 'over';

    /** What each side is given: nothing, a code of their own on a coupon's terms, or bonus points. */
    public const REWARD_NONE = 'none';

    public const REWARD_COUPON = 'coupon';

    public const REWARD_POINTS = 'points';

    public const REWARDS = [self::REWARD_NONE => 'Nothing', self::REWARD_COUPON => 'A Code of Their Own', self::REWARD_POINTS => 'Bonus Points'];

    /** Who is given each reward: the referrer, and the new customer they referred. */
    public const SIDES = ['referrer', 'referred'];

    /** What qualifies a referral: the new customer's first purchase, paid in full. */
    public const FIRST_PURCHASE = 'first_purchase';

    public const QUALIFICATIONS = [self::FIRST_PURCHASE => 'First Purchase, Paid in Full'];

    public const MAX_NAME = 100;

    public const MAX_WAITING_DAYS = 365;

    public const MAX_VALID_DAYS = 3650;

    public const MAX_LIMIT = 1000000;

    public const MAX_AMOUNT = 1000000;

    /** Where it stands today, set by the service for its answer. */
    public ?string $currentState = null;

    protected $fillable = [
        'workspace_id',
        'name',
        'referrer_reward',
        'referrer_coupon_id',
        'referrer_valid_days',
        'referrer_programme_id',
        'referrer_points',
        'referred_reward',
        'referred_coupon_id',
        'referred_valid_days',
        'referred_programme_id',
        'referred_points',
        'qualification',
        'minimum_purchase',
        'waiting_days',
        'per_referrer_limit',
        'total_limit',
        'starts_on',
        'ends_on',
        'status',
        'activated_at',
        'ended_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'workspace_id'          => 'integer',
        'referrer_coupon_id'    => 'integer',
        'referrer_valid_days'   => 'integer',
        'referrer_programme_id' => 'integer',
        'referrer_points'       => 'integer',
        'referred_coupon_id'    => 'integer',
        'referred_valid_days'   => 'integer',
        'referred_programme_id' => 'integer',
        'referred_points'       => 'integer',
        'minimum_purchase'      => 'decimal:2',
        'waiting_days'          => 'integer',
        'per_referrer_limit'    => 'integer',
        'total_limit'           => 'integer',
        'starts_on'             => 'date',
        'ends_on'               => 'date',
        'activated_at'          => 'datetime',
        'ended_at'              => 'datetime',
        'created_by'            => 'integer',
        'updated_by'            => 'integer',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function referrerCoupon(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCoupon::class, 'referrer_coupon_id');
    }

    public function referrerProgramme(): BelongsTo
    {
        return $this->belongsTo(LoyaltyProgramme::class, 'referrer_programme_id');
    }

    public function referredCoupon(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCoupon::class, 'referred_coupon_id');
    }

    public function referredProgramme(): BelongsTo
    {
        return $this->belongsTo(LoyaltyProgramme::class, 'referred_programme_id');
    }

    public function referrals(): HasMany
    {
        return $this->hasMany(LoyaltyReferral::class, 'referral_programme_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Where it stands on $day (Y-m-d): scheduled before its first day and over after its last while active. */
    public function stateOn(string $day): string
    {
        if ($this->status !== self::ACTIVE) {
            return $this->status;
        }

        return match (true) {
            $this->starts_on !== null && $this->starts_on->toDateString() > $day => self::SCHEDULED,
            $this->ends_on !== null && $this->ends_on->toDateString() < $day     => self::OVER,
            default                                                             => self::ACTIVE,
        };
    }

    /** Whether it takes referrals on $day: active, and running that day. */
    public function takesOn(string $day): bool
    {
        return $this->stateOn($day) === self::ACTIVE;
    }
}
