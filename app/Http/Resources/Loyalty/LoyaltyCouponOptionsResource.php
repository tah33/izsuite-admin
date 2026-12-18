<?php

namespace App\Http\Resources\Loyalty;

use App\Models\User\LoyaltyCoupon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Doc 21 Phase G1a: what a coupon's form offers - the channels whose apps are on, the customer groups, categories and brands. */
class LoyaltyCouponOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $options = $this->resource;

        return [
            'channels'   => array_map(fn (string $channel) => ['value' => $channel, 'label' => LoyaltyCoupon::CHANNELS[$channel]], $options['channels']),
            'groups'     => $options['groups']->map(fn ($group) => ['id' => $group->id, 'name' => $group->name])->values(),
            'categories' => $options['categories']->map(fn ($category) => ['id' => $category->id, 'name' => $category->name])->values(),
            'brands'     => $options['brands']->map(fn ($brand) => ['id' => $brand->id, 'name' => $brand->name])->values(),
        ];
    }
}
