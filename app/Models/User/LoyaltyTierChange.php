<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change of a loyalty member's tier (Doc 21 Phase F3a, 21.25), never
 * changed once written: from which tier to which - none for no tier - up or
 * down, the new tier's basis as measured then, why, on which day, and the
 * user, the scheduler or the system making it. A journey with the Loyalty
 * Tier Change trigger takes each change to another tier.
 */
class LoyaltyTierChange extends Model
{
    public const UP = 'up';

    public const DOWN = 'down';

    /** A user, by hand. */
    public const SOURCE_API = 'api';

    /** The daily review. */
    public const SOURCE_SCHEDULER = 'scheduler';

    /** At once, as a sale's points were made available or a member joined. */
    public const SOURCE_SYSTEM = 'system';

    public const UPDATED_AT = null;

    protected $fillable = [
        'workspace_id',
        'membership_id',
        'programme_id',
        'contact_id',
        'from_tier_id',
        'to_tier_id',
        'direction',
        'measured',
        'reason',
        'occurred_on',
        'user_id',
        'source',
    ];

    protected $casts = [
        'measured'    => 'decimal:2',
        'occurred_on' => 'date',
    ];

    public function membership(): BelongsTo
    {
        return $this->belongsTo(LoyaltyMembership::class, 'membership_id');
    }

    public function fromTier(): BelongsTo
    {
        return $this->belongsTo(LoyaltyTier::class, 'from_tier_id');
    }

    public function toTier(): BelongsTo
    {
        return $this->belongsTo(LoyaltyTier::class, 'to_tier_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
