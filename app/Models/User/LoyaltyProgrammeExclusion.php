<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What earns a loyalty programme's members no points (Doc 21 Phase F1a,
 * 21.22's ineligible products): an item, a category or a brand.
 */
class LoyaltyProgrammeExclusion extends Model
{
    protected $fillable = [
        'programme_id',
        'item_id',
        'item_category_id',
        'item_brand_id',
    ];

    protected $casts = [
        'item_id'          => 'integer',
        'item_category_id' => 'integer',
        'item_brand_id'    => 'integer',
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
