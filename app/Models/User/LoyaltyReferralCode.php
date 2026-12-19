<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Doc 21 Phase H3a: a referrer's own code (21.28) - one for each customer of
 * the business, kept across its programmes, made by the business or by the
 * customer in their store account, and shared as it is or in its link. One
 * the business blocks refers no one more.
 */
class LoyaltyReferralCode extends Model
{
    /** Who made it: the business, or the customer in their store account. */
    public const SOURCE_API = 'api';

    public const SOURCE_STOREFRONT = 'storefront';

    public const MAX_CODE = 20;

    public const MAX_REASON = 500;

    /** Its link at each of the business's live stores, set by the service for its answer. */
    public array $links = [];

    protected $fillable = [
        'workspace_id',
        'contact_id',
        'code',
        'source',
        'blocked_at',
        'blocked_reason',
        'blocked_by',
        'created_by',
    ];

    protected $casts = [
        'workspace_id' => 'integer',
        'contact_id'   => 'integer',
        'blocked_at'   => 'datetime',
        'blocked_by'   => 'integer',
        'created_by'   => 'integer',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function blocker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_by');
    }

    public function referrals(): HasMany
    {
        return $this->hasMany(LoyaltyReferral::class, 'referral_code_id');
    }

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }
}
