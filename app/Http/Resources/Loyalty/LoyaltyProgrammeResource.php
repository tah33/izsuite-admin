<?php

namespace App\Http\Resources\Loyalty;

use App\Models\User\LoyaltyEarningRule;
use App\Models\User\LoyaltyProgrammeExclusion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase F1a: a loyalty programme, as the list shows it - and,
 * detailed, as its page does: where, for whom and through which channels it
 * issues points; its earning rules and exclusions, each with what it names;
 * what eligible sales value leaves out; when points become usable, expire
 * and what they are worth; its terms; who added it, and when it was made
 * active, paused and ended.
 */
class LoyaltyProgrammeResource extends JsonResource
{
    public bool $detailed = false;

    /** The programme as its page shows it. */
    public static function detailed(mixed $resource): static
    {
        $resource = new static($resource);
        $resource->detailed = true;

        return $resource;
    }

    public function toArray(Request $request): array
    {
        $list = [
            'id'            => $this->id,
            'name'          => $this->name,
            'points_name'   => $this->points_name,
            'status'        => $this->status,
            'starts_on'     => $this->starts_on?->toDateString(),
            'ends_on'       => $this->ends_on?->toDateString(),
            'earn_points'   => $this->earn_points,
            'earn_per'      => $this->earn_per,
            'all_locations' => (bool) $this->all_locations,
            'locations'     => $this->locations->pluck('name')->values(),
            'updated_at'    => $this->updated_at?->toIso8601String(),
            'updated_by'    => $this->updater?->name,
        ];

        if (! $this->detailed) {
            return $list;
        }

        return [
            ...$list,
            'location_ids'        => $this->locations->pluck('id')->values(),
            'channels'            => $this->channels ?? [],
            'all_customers'       => (bool) $this->all_customers,
            'group_ids'           => $this->groups->pluck('id')->values(),
            'groups'              => $this->groups->pluck('name')->values(),
            'rules'               => $this->rules->map(fn (LoyaltyEarningRule $rule) => [
                'id'               => $rule->id,
                'kind'             => $rule->kind,
                'item_id'          => $rule->item_id,
                'item_category_id' => $rule->item_category_id,
                'item_brand_id'    => $rule->item_brand_id,
                'subject'          => ($rule->item ?? $rule->category ?? $rule->brand)?->name,
                'min_quantity'     => $rule->min_quantity,
                'points'           => $rule->points,
            ])->values(),
            'exclusions'          => $this->exclusions->map(fn (LoyaltyProgrammeExclusion $exclusion) => [
                'id'               => $exclusion->id,
                'item_id'          => $exclusion->item_id,
                'item_category_id' => $exclusion->item_category_id,
                'item_brand_id'    => $exclusion->item_brand_id,
                'subject'          => ($exclusion->item ?? $exclusion->category ?? $exclusion->brand)?->name,
            ])->values(),
            'exclude_tax'         => (bool) $this->exclude_tax,
            'exclude_shipping'    => (bool) $this->exclude_shipping,
            'exclude_discounts'   => (bool) $this->exclude_discounts,
            'exclude_gift_cards'  => (bool) $this->exclude_gift_cards,
            'return_days'         => $this->return_days,
            'expiry_months'       => $this->expiry_months,
            'notify_tier_changes' => (bool) $this->notify_tier_changes,
            'redeem_points'       => $this->redeem_points,
            'redeem_value'        => $this->redeem_value,
            'redeem_minimum'      => $this->redeem_minimum,
            'redeem_max_percent'  => $this->redeem_max_percent,
            'terms'               => $this->terms,
            'created_at'          => $this->created_at?->toIso8601String(),
            'created_by'          => $this->creator?->name,
            'activated_at'        => $this->activated_at?->toIso8601String(),
            'paused_at'           => $this->paused_at?->toIso8601String(),
            'ended_at'            => $this->ended_at?->toIso8601String(),
        ];
    }
}
