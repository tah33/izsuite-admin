<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Doc 21 Phase H3a: a referral (21.28) - a new customer's first sale carrying
 * a referrer's code, under the programme then taking referrals: the code as
 * it was given, both contacts, where the sale was made and the sale itself.
 * Pending until it qualifies; Phase H3c qualifies it, rewards it or rules
 * it out.
 */
class LoyaltyReferral extends Model
{
    public const PENDING = 'pending';

    public const QUALIFIED = 'qualified';

    public const REWARDED = 'rewarded';

    public const DISQUALIFIED = 'disqualified';

    public const STATUSES = [self::PENDING, self::QUALIFIED, self::REWARDED, self::DISQUALIFIED];

    /** Where its sale was made. */
    public const CHANNELS = ['store' => 'Online Store', 'sales' => 'Sales', 'pos' => 'Point of Sale'];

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
        'status',
        'reason',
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
}
