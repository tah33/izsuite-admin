<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Doc 21 Phase H3a: a referral (21.28) - a new customer's first sale carrying
 * a referrer's code, under the programme then taking referrals: the code as
 * it was given, both contacts, where the sale was made and the sale itself.
 * Phase H3c: pending until its purchase is paid in full and its programme's
 * days to wait have passed; then rewarded - or qualified but held, saying
 * why, for the business to approve - or disqualified, saying why. Rewarded
 * and disqualified are final.
 */
class LoyaltyReferral extends Model
{
    public const PENDING = 'pending';

    public const QUALIFIED = 'qualified';

    public const REWARDED = 'rewarded';

    public const DISQUALIFIED = 'disqualified';

    public const STATUSES = [self::PENDING, self::QUALIFIED, self::REWARDED, self::DISQUALIFIED];

    /** Not settled yet: it may still be rewarded, or ruled out. */
    public const OPEN = [self::PENDING, self::QUALIFIED];

    /** Where its sale was made. */
    public const CHANNELS = ['store' => 'Online Store', 'sales' => 'Sales', 'pos' => 'Point of Sale'];

    /** What changed it, in the activity log: a user's doing, or the scheduler's. */
    public const SOURCE_API = 'api';

    public const SOURCE_SCHEDULER = 'scheduler';

    public const MAX_REASON = 500;

    /** What each side is to be given and what stands in its way, set by the service for its answer. */
    public array $sides = [];

    protected $fillable = [
        'workspace_id',
        'referral_programme_id',
        'referral_code_id',
        'code',
        'referrer_contact_id',
        'referred_contact_id',
        'channel',
        'ecommerce_order_id',
        'sales_document_id',
        'paid_on',
        'status',
        'reason',
        'qualified_at',
        'rewarded_at',
        'review',
        'reviewed_by',
        'reviewed_at',
        'referrer_coupon_id',
        'referrer_entry_id',
        'referrer_note',
        'referred_coupon_id',
        'referred_entry_id',
        'referred_note',
        'ip_address',
    ];

    protected $casts = [
        'workspace_id'          => 'integer',
        'referral_programme_id' => 'integer',
        'referral_code_id'      => 'integer',
        'referrer_contact_id'   => 'integer',
        'referred_contact_id'   => 'integer',
        'ecommerce_order_id'    => 'integer',
        'sales_document_id'     => 'integer',
        'paid_on'               => 'date',
        'qualified_at'          => 'datetime',
        'rewarded_at'           => 'datetime',
        'review'                => 'array',
        'reviewed_by'           => 'integer',
        'reviewed_at'           => 'datetime',
        'referrer_coupon_id'    => 'integer',
        'referrer_entry_id'     => 'integer',
        'referred_coupon_id'    => 'integer',
        'referred_entry_id'     => 'integer',
    ];

    public function programme(): BelongsTo
    {
        return $this->belongsTo(LoyaltyReferralProgramme::class, 'referral_programme_id');
    }

    public function referralCode(): BelongsTo
    {
        return $this->belongsTo(LoyaltyReferralCode::class, 'referral_code_id');
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'referrer_contact_id');
    }

    public function referred(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'referred_contact_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(EcommerceOrder::class, 'ecommerce_order_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class, 'sales_document_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** The code the referrer was given. */
    public function referrerCoupon(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCoupon::class, 'referrer_coupon_id');
    }

    /** The points the referrer was given. */
    public function referrerEntry(): BelongsTo
    {
        return $this->belongsTo(LoyaltyPointEntry::class, 'referrer_entry_id');
    }

    /** The code the new customer was given. */
    public function referredCoupon(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCoupon::class, 'referred_coupon_id');
    }

    /** The points the new customer was given. */
    public function referredEntry(): BelongsTo
    {
        return $this->belongsTo(LoyaltyPointEntry::class, 'referred_entry_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** The day (Y-m-d) its programme's days to wait have passed, from the day its purchase was paid in full - none while it is not. */
    public function dueOn(): ?string
    {
        return $this->paid_on?->copy()->addDays((int) $this->programme->waiting_days)->toDateString();
    }

    /** The name of its $side, as the activity log writes it: the referrer, or the customer they referred. */
    public function nameOf(string $side): string
    {
        return $this->{$side}?->name ?? 'a former customer';
    }
}
