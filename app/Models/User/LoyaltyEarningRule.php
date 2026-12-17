<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of a loyalty programme's earning rules beyond spending (Doc 21 Phase
 * F1a, 21.22): points for each unit of an item, a category or a brand
 * bought; once for a sale of at least so many units; once for a member's
 * first purchase, for joining, or in their birthday month. Referrals come
 * with Phase H, manual adjustments with Phase F2a.
 */
class LoyaltyEarningRule extends Model
{
    public const ITEM = 'item';

    public const CATEGORY = 'category';

    public const BRAND = 'brand';

    public const QUANTITY = 'quantity';

    public const FIRST_PURCHASE = 'first_purchase';

    public const JOINING = 'joining';

    public const BIRTHDAY = 'birthday';

    public const KINDS = [
        self::ITEM           => 'An Item Bought',
        self::CATEGORY       => 'A Category Bought',
        self::BRAND          => 'A Brand Bought',
        self::QUANTITY       => 'Quantity Bought',
        self::FIRST_PURCHASE => 'First Purchase',
        self::JOINING        => 'Joining',
        self::BIRTHDAY       => 'Birthday',
    ];

    /** What each kind names: an item, a category or a brand - the others none. */
    public const SUBJECTS = [self::ITEM => 'item_id', self::CATEGORY => 'item_category_id', self::BRAND => 'item_brand_id'];

    public const MAX_QUANTITY = 100000;

    protected $fillable = [
        'programme_id',
        'kind',
        'item_id',
        'item_category_id',
        'item_brand_id',
        'min_quantity',
        'points',
    ];

    protected $casts = [
        'item_id'          => 'integer',
        'item_category_id' => 'integer',
        'item_brand_id'    => 'integer',
        'min_quantity'     => 'integer',
        'points'           => 'integer',
    ];

    public function programme(): BelongsTo
    {
        return $this->belongsTo(LoyaltyProgramme::class, 'programme_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ItemCategory::class, 'item_category_id');
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(ItemBrand::class, 'item_brand_id');
    }
}
