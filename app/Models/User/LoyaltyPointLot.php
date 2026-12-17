<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Points that became available together (Doc 21 Phase F2a): how many, how
 * many are left, and the day they expire - none, they never do. Points
 * leaving a membership are taken from the lots that expire soonest; a lot
 * past its day expires whole. A membership's lots hold its available points.
 *
 * @property int $id
 * @property int $membership_id
 * @property int $entry_id
 * @property int $points
 * @property int $remaining
 * @property ?\Illuminate\Support\Carbon $expires_on
 */
class LoyaltyPointLot extends Model
{
    protected $fillable = [
        'membership_id',
        'entry_id',
        'points',
        'remaining',
        'expires_on',
    ];

    protected $casts = [
        'points'     => 'integer',
        'remaining'  => 'integer',
        'expires_on' => 'date',
    ];

    public function membership(): BelongsTo
    {
        return $this->belongsTo(LoyaltyMembership::class, 'membership_id');
    }
}
