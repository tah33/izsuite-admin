<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's review of a product (Doc 19 section 19.34 - Phase I4a): its
 * rating, 1 to 5, an optional title and their words, written on a storefront
 * by a customer signed in to their account - one each - and kept by the
 * account's name and e-mail as they were. Its words are never changed by the
 * business (19.34): it is moderated by where it stands -
 *
 * - Pending, waiting for the business - every review while Settings →
 *   eCommerce has them moderated, and, while they are published at once, one
 *   holding a link or a word the business holds back (held_for);
 * - Published, on the product's page in every storefront that shows it;
 * - Rejected, with its reason - kept, and shown to its writer alone;
 * - Archived, taken off the product's page and kept;
 * - from Phase I4b, Reported - published, with customers' reports the
 *   business has not answered yet (reports()) - still shown until it keeps
 *   it (Published again), rejects or archives it.
 *
 * Verified Purchase is not kept: it is read as the review is shown, from the
 * writer's account having a confirmed order of the product, not cancelled.
 */
class EcommerceReview extends Model
{
    public const PENDING = 'pending';

    public const PUBLISHED = 'published';

    public const REJECTED = 'rejected';

    public const ARCHIVED = 'archived';

    /** Phase I4b: published, with reports the business has not answered yet - still shown until it does. */
    public const REPORTED = 'reported';

    public const STATUSES = [self::PENDING, self::PUBLISHED, self::REPORTED, self::REJECTED, self::ARCHIVED];

    /** Phase I4b: the statuses shown on a product's page, and counted in its rating. */
    public const SHOWN = [self::PUBLISHED, self::REPORTED];

    /** Why one waited for moderation though reviews are published at once. */
    public const HELD_FOR_LINK = 'link';

    public const HELD_FOR_WORDS = 'words';

    protected $fillable = [
        'storefront_id',
        'catalog_product_id',
        'storefront_customer_id',
        'customer_name',
        'customer_email',
        'rating',
        'title',
        'body',
        'status',
        'held_for',
        'rejection_reason',
        'moderated_at',
        'moderated_by',
    ];

    protected $casts = [
        'workspace_id'           => 'integer',
        'storefront_id'          => 'integer',
        'catalog_product_id'     => 'integer',
        'storefront_customer_id' => 'integer',
        'rating'                 => 'integer',
        'moderated_at'           => 'datetime',
        'moderated_by'           => 'integer',
    ];

    /**
     * The name its page shows: the writer's first name and their last name's
     * initial ("Karim R."), never their whole name or e-mail.
     */
    public function shownName(): string
    {
        $words = preg_split('/\s+/u', trim($this->customer_name)) ?: [];
        $first = $words[0] ?? '';

        return count($words) > 1 ? $first.' '.mb_strtoupper(mb_substr((string) end($words), 0, 1)).'.' : $first;
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function storefront(): BelongsTo
    {
        return $this->belongsTo(Storefront::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogProduct::class, 'catalog_product_id');
    }

    public function customerAccount(): BelongsTo
    {
        return $this->belongsTo(StorefrontCustomer::class, 'storefront_customer_id');
    }

    public function moderator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderated_by');
    }

    /** Phase I4b: customers' reports on it, open and answered. */
    public function reports(): HasMany
    {
        return $this->hasMany(EcommerceReviewReport::class);
    }
}
