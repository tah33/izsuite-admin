<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One movement of a member's points (Doc 21 Phase F2a, 21.23), never
 * changed once written: its type, what earned them, the points it adds to
 * or takes from their available and pending points, the balances after
 * it, the day it happened and the day the points it adds expire, its
 * reason, and who made it - a user, or the scheduler.
 *
 * Points are not money: no entry is a payment or a receivable.
 *
 * @property int $id
 * @property int $membership_id
 * @property string $type
 * @property ?string $rule
 * @property int $points
 * @property int $pending
 * @property int $balance
 * @property int $pending_balance
 * @property \Illuminate\Support\Carbon $occurred_on
 * @property ?\Illuminate\Support\Carbon $expires_on
 * @property ?string $reason
 * @property string $source
 */
class LoyaltyPointEntry extends Model
{
    /** Written once: it has no updated_at. */
    public const UPDATED_AT = null;

    /** Available at once: joining, a birthday. */
    public const EARNED = 'earned';

    /** Earned by a sale, not yet usable (Phase F2c). */
    public const PENDING = 'pending';

    /** Pending points made usable (Phase F2c). */
    public const ACTIVATED = 'activated';

    /** Spent on a sale (Phase G). */
    public const REDEEMED = 'redeemed';

    /** Taken back by a credit note or a void (Phase F2c). */
    public const REVERSED = 'reversed';

    /** Past their expiry day, or lapsed as the membership closed. */
    public const EXPIRED = 'expired';

    /** Added or taken away by hand, with a reason. */
    public const ADJUSTMENT = 'adjustment';

    /** Doc 21 Phase J5b: moved from one membership to another as their customers were merged - an entry in each ledger, neither earned nor spent. */
    public const MOVED = 'moved';

    public const TYPES = [self::EARNED, self::PENDING, self::ACTIVATED, self::REDEEMED, self::REVERSED, self::EXPIRED, self::ADJUSTMENT, self::MOVED];

    /** The most points one adjustment adds or takes away. */
    public const MAX_ADJUSTMENT = 1000000;

    public const MAX_REASON = 500;

    public const SOURCE_API = 'api';

    public const SOURCE_SCHEDULER = 'scheduler';

    /** Doc 21 Phase G3e: an online order's points, spent as the shopper placed it. */
    public const SOURCE_STOREFRONT = 'storefront';

    /** Doc 21 Phase G4c: bonus points a journey gave. */
    public const SOURCE_JOURNEY = 'journey';

    /** Doc 21 Phase H3c: bonus points a referral gave. */
    public const SOURCE_REFERRAL = 'referral';

    protected $fillable = [
        'workspace_id',
        'membership_id',
        'programme_id',
        'contact_id',
        'type',
        'rule',
        'points',
        'pending',
        'value',
        'balance',
        'pending_balance',
        'sales_document_id',
        'ecommerce_order_id',
        'occurred_on',
        'expires_on',
        'reason',
        'user_id',
        'source',
    ];

    protected $casts = [
        'points'          => 'integer',
        'pending'         => 'integer',
        'value'           => 'decimal:2',
        'balance'         => 'integer',
        'pending_balance' => 'integer',
        'occurred_on'     => 'date',
        'expires_on'      => 'date',
    ];

    public function membership(): BelongsTo
    {
        return $this->belongsTo(LoyaltyMembership::class, 'membership_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function salesDocument(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class);
    }

    /** Doc 21 Phase G3e: the online order whose points it spent or gave back - before its invoice, and after beside it. */
    public function ecommerceOrder(): BelongsTo
    {
        return $this->belongsTo(EcommerceOrder::class);
    }
}
