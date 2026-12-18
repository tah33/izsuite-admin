<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Doc 21 Phase G1a: an item, a category or a brand a coupon is for, when not the whole sale. */
class LoyaltyCouponItem extends Model
{
    protected $fillable = [
        'coupon_id',
        'item_id',
        'item_category_id',
        'item_brand_id',
    ];

    protected $casts = [
        'item_id'          => 'integer',
        'item_category_id' => 'integer',
        'item_brand_id'    => 'integer',
    ];

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCoupon::class, 'coupon_id');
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
