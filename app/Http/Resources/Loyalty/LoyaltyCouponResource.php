<?php

namespace App\Http\Resources\Loyalty;

use App\Models\User\LoyaltyCouponItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase G1a: a coupon as its list shows it - its name and code, what
 * it takes off, its days, channels and where it stands today - or detailed,
 * as its page and form do: for whom and on what, the least the sale comes
 * to, its uses, its stacking, and who added and changed it.
 */
class LoyaltyCouponResource extends JsonResource
{
    public bool $detailed = false;

    public static function detailed(mixed $resource): static
    {
        $resource = new static($resource);
        $resource->detailed = true;

        return $resource;
    }

    public function toArray(Request $request): array
    {
        $list = [
            'id'             => $this->id,
            'name'           => $this->name,
            'code'           => $this->code,
            'discount_type'  => $this->discount_type,
            'discount_value' => $this->discount_value,
            'max_discount'   => $this->max_discount,
            'starts_on'      => $this->starts_on?->toDateString(),
            'ends_on'        => $this->ends_on?->toDateString(),
            'channels'       => $this->channels ?? [],
            'status'         => $this->currentState ?? $this->status,
            // Its uses - its sales made and not voided (Doc 21 Phase G2a).
            'uses'           => (int) ($this->uses ?? 0),
        ];

        if (! $this->detailed) {
            return $list;
        }

        return [
            ...$list,
            'saved_status'       => $this->status,
            'all_customers'      => (bool) $this->all_customers,
            'group_ids'          => $this->groups->pluck('id')->values(),
            'groups'             => $this->groups->pluck('name')->values(),
            // Doc 21 Phase G4a: a code of one customer's own - a reward's.
            'customer'           => $this->contact_id ? ['id' => $this->contact_id, 'name' => $this->contact?->name] : null,
            'all_items'          => (bool) $this->all_items,
            'items'              => $this->items->map(fn (LoyaltyCouponItem $item) => [
                'item_id'          => $item->item_id,
                'item_category_id' => $item->item_category_id,
                'item_brand_id'    => $item->item_brand_id,
                'subject'          => ($item->item ?? $item->category ?? $item->brand)?->name,
            ])->values(),
            'minimum'            => $this->minimum,
            'usage_limit'        => $this->usage_limit,
            'per_customer_limit' => $this->per_customer_limit,
            'combines'           => (bool) $this->combines,
            'activated'          => $this->activated_at !== null,
            'created_at'         => $this->created_at?->toIso8601String(),
            'created_by'         => $this->creator?->name,
            'updated_at'         => $this->updated_at?->toIso8601String(),
            'updated_by'         => $this->updater?->name,
        ];
    }
}
