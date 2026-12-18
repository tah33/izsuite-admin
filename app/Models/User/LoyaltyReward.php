<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Doc 21 Phase G4a: a loyalty programme's reward (21.24) - what its points
 * buy beyond its rate: a percentage off with its most, an amount off, free
 * shipping or a free item, each given as a single-use code of the member's
 * own, or another benefit the business gives by hand. Active or inactive;
 * one a member redeemed is kept.
 *
 * @property int $points
 * @property string $kind
 */
class LoyaltyReward extends Model
{
    public const PERCENTAGE = 'percentage';

    public const AMOUNT = 'amount';

    public const FREE_SHIPPING = 'free_shipping';

    public const FREE_ITEM = 'free_item';

    public const BENEFIT = 'benefit';

    public const KINDS = [self::PERCENTAGE, self::AMOUNT, self::FREE_SHIPPING, self::FREE_ITEM, self::BENEFIT];

    /** The kinds given as a code - each its coupon's discount type. */
    public const CODED = [self::PERCENTAGE, self::AMOUNT, self::FREE_SHIPPING, self::FREE_ITEM];

    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const STATUSES = [self::ACTIVE, self::INACTIVE];

    public const MAX_NAME = 100;

    public const MAX_DESCRIPTION = 500;

    public const MAX_DAYS = 3650;

    public const MAX_REWARDS = 50;

    protected $fillable = [
        'workspace_id',
        'programme_id',
        'name',
        'description',
        'points',
        'kind',
        'value',
        'max_discount',
        'item_id',
        'minimum',
        'valid_days',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'points'       => 'integer',
        'value'        => 'decimal:2',
        'max_discount' => 'decimal:2',
        'minimum'      => 'decimal:2',
        'valid_days'   => 'integer',
    ];

    public function programme(): BelongsTo
    {
        return $this->belongsTo(LoyaltyProgramme::class, 'programme_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(LoyaltyRewardRedemption::class, 'reward_id');
    }

    /** Whether it is given as a code - not a benefit given by hand. */
    public function isCoded(): bool
    {
        return in_array($this->kind, self::CODED, true);
    }
}
