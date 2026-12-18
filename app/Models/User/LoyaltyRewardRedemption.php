<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Doc 21 Phase G4a: a reward a member redeemed (21.24) - the points it took
 * and the code it issued, or the benefit given by hand; cancelled, its points
 * were given back.
 *
 * @property int $points
 * @property string $status
 */
class LoyaltyRewardRedemption extends Model
{
    public const ISSUED = 'issued';

    public const GIVEN = 'given';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'workspace_id',
        'reward_id',
        'membership_id',
        'coupon_id',
        'points',
        'status',
        'created_by',
        'cancelled_by',
        'cancelled_at',
    ];

    protected $casts = [
        'points'       => 'integer',
        'cancelled_at' => 'datetime',
    ];

    public function reward(): BelongsTo
    {
        return $this->belongsTo(LoyaltyReward::class, 'reward_id');
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(LoyaltyMembership::class, 'membership_id');
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCoupon::class, 'coupon_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
