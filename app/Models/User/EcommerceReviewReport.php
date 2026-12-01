<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer's report on a published product review (Doc 19 section 19.34 -
 * Phase I4b): why it should not be there and their comments, from their
 * account - one each. It is open until the business answers the review -
 * keeping, rejecting or archiving it - which closes every open report on it.
 */
class EcommerceReviewReport extends Model
{
    /** Why a customer reports a review, in their words. */
    public const REASON_WORDS = [
        'spam'      => 'Spam or advertising',
        'offensive' => 'Offensive or abusive',
        'off_topic' => 'Not about this product',
        'other'     => 'Something else',
    ];

    public const OTHER = 'other';

    protected $fillable = [
        'storefront_customer_id',
        'reason',
        'comments',
        'answered_at',
        'answered_by',
    ];

    protected $casts = [
        'ecommerce_review_id'    => 'integer',
        'storefront_customer_id' => 'integer',
        'answered_at'            => 'datetime',
        'answered_by'            => 'integer',
    ];

    public function review(): BelongsTo
    {
        return $this->belongsTo(EcommerceReview::class, 'ecommerce_review_id');
    }

    public function customerAccount(): BelongsTo
    {
        return $this->belongsTo(StorefrontCustomer::class, 'storefront_customer_id');
    }
}
