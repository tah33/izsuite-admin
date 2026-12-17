<?php

namespace App\Http\Resources\Loyalty;

use App\Models\User\LoyaltyProgramme;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase F1a: what a loyalty programme is made from - the user's
 * locations, and whether they may choose every one; the customer groups;
 * the sales channels whose apps are on; the categories and brands. Its
 * amounts are in the base currency, which the pages have already.
 */
class LoyaltyProgrammeOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $options = $this->resource;

        return [
            'locations'      => $options['locations']->map(fn ($location) => ['id' => $location->id, 'name' => $location->name])->values(),
            'every_location' => $options['every_location'],
            'groups'         => $options['groups']->map(fn ($group) => ['id' => $group->id, 'name' => $group->name])->values(),
            'channels'       => array_map(fn (string $channel) => ['value' => $channel, 'label' => LoyaltyProgramme::CHANNELS[$channel]], $options['channels']),
            'categories'     => $options['categories']->map(fn ($category) => ['id' => $category->id, 'name' => $category->name])->values(),
            'brands'         => $options['brands']->map(fn ($brand) => ['id' => $brand->id, 'name' => $brand->name])->values(),
        ];
    }
}
