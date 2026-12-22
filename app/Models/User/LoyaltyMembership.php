<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's membership of a loyalty programme (Doc 21 Phase F2a, 21.21):
 * its number, the day they joined, its status and its points - available,
 * pending, redeemed and expired - each movement of them an entry in its
 * ledger. Suspended, it earns nothing, its history kept; closed, its points
 * lapse and it changes no more. A customer has one membership of a
 * programme at a time that is not closed: two contacts merged that both had
 * one, the merged one's is closed, its points moved to the other, which it
 * names (Phase J5b).
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $programme_id
 * @property int $contact_id
 * @property string $number
 * @property string $status
 * @property \Illuminate\Support\Carbon $joined_on
 * @property int $available_points
 * @property int $pending_points
 * @property int $redeemed_points
 * @property int $expired_points
 * @property ?string $status_reason
 * @property ?int $merged_into_id
 */
class LoyaltyMembership extends Model
{
    public const ACTIVE = 'active';

    public const SUSPENDED = 'suspended';

    public const CLOSED = 'closed';

    public const STATUSES = [self::ACTIVE, self::SUSPENDED, self::CLOSED];

    /** The workspace_sequences counter its numbers come from, and what they start with. */
    public const NUMBER_SEQUENCE = 'loyalty_member';

    public const NUMBER_PREFIX = 'LM-';

    /** The longest reason a suspension or closing keeps. */
    public const MAX_REASON = 500;

    protected $fillable = [
        'workspace_id',
        'programme_id',
        'contact_id',
        'number',
        'status',
        'tier_id',
        'tier_since',
        'tier_grace_until',
        'tier_by_hand',
        'tier_reviewed_on',
        'joined_on',
        'available_points',
        'pending_points',
        'redeemed_points',
        'expired_points',
        'status_reason',
        'suspended_at',
        'closed_at',
        'merged_into_id',
        'created_by',
        'updated_by',
    ];

    protected $attributes = [
        'status'           => self::ACTIVE,
        'available_points' => 0,
        'pending_points'   => 0,
        'redeemed_points'  => 0,
        'expired_points'   => 0,
        'tier_by_hand'     => false,
    ];

    protected $casts = [
        'joined_on'        => 'date',
        'tier_since'       => 'date',
        'tier_grace_until' => 'date',
        'tier_by_hand'     => 'boolean',
        'tier_reviewed_on' => 'date',
        'available_points' => 'integer',
        'pending_points'   => 'integer',
        'redeemed_points'  => 'integer',
        'expired_points'   => 'integer',
        'suspended_at'     => 'datetime',
        'closed_at'        => 'datetime',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function programme(): BelongsTo
    {
        return $this->belongsTo(LoyaltyProgramme::class, 'programme_id');
    }

    /** Doc 21 Phase F3a: its tier - none until it qualifies for one. */
    public function tier(): BelongsTo
    {
        return $this->belongsTo(LoyaltyTier::class, 'tier_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(LoyaltyPointEntry::class, 'membership_id');
    }

    public function lots(): HasMany
    {
        return $this->hasMany(LoyaltyPointLot::class, 'membership_id');
    }

    /** Doc 21 Phase J5b: the memberships merged into it, as their customers were. */
    public function merged(): HasMany
    {
        return $this->hasMany(self::class, 'merged_into_id');
    }

    /** The one it was merged into, which has its points now. */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isClosed(): bool
    {
        return $this->status === self::CLOSED;
    }
}
