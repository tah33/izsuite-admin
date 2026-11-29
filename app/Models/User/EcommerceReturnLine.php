<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product of a return request (Doc 19 Phase I1a): its order line, as it was ordered, and how many go back - and (Phase I1b) its condition as it came back, or not_returned. */
class EcommerceReturnLine extends Model
{
    protected $fillable = [
        'ecommerce_order_line_id',
        'title',
        'quantity',
        'condition',
        'position',
    ];

    protected $casts = [
        'ecommerce_order_line_id' => 'integer',
        'quantity'                => 'decimal:3',
        'position'                => 'integer',
    ];

    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(EcommerceOrderLine::class, 'ecommerce_order_line_id');
    }
}
