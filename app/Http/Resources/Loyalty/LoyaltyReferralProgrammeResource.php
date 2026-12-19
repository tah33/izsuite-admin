<?php

namespace App\Http\Resources\Loyalty;

use App\Models\User\LoyaltyReferralProgramme;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase H3a: a referral programme as its list shows it - its name,
 * what each side is given, its waiting period, days, where it stands today
 * and its referrals - or detailed, as its page and form do: each reward's
 * coupon and days or programme and points, what qualifies a referral, its
 * least purchase and limits, and who added and changed it.
 */
class LoyaltyReferralProgrammeResource extends JsonResource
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
            'id'              => $this->id,
            'name'            => $this->name,
            'referrer_reward' => $this->referrer_reward,
            'referred_reward' => $this->referred_reward,
            'waiting_days'    => $this->waiting_days,
            'starts_on'       => $this->starts_on?->toDateString(),
            'ends_on'         => $this->ends_on?->toDateString(),
            'status'          => $this->currentState ?? $this->status,
            'referrals'       => (int) ($this->referrals_count ?? 0),
        ];

        if (! $this->detailed) {
            return $list;
        }

        $sides = [];

        foreach (LoyaltyReferralProgramme::SIDES as $side) {
            $coupon    = $this->{"{$side}Coupon"};
            $programme = $this->{"{$side}Programme"};

            $sides += [
                "{$side}_coupon_id"    => $this->{"{$side}_coupon_id"},
                "{$side}_coupon"       => $coupon ? ['name' => $coupon->name, 'code' => $coupon->code, 'status' => $coupon->status] : null,
                "{$side}_valid_days"   => $this->{"{$side}_valid_days"},
                "{$side}_programme_id" => $this->{"{$side}_programme_id"},
                "{$side}_programme"    => $programme ? ['name' => $programme->name, 'points_name' => $programme->points_name, 'status' => $programme->status] : null,
                "{$side}_points"       => $this->{"{$side}_points"},
            ];
        }

        return [
            ...$list,
            ...$sides,
            'saved_status'       => $this->status,
            'qualification'      => $this->qualification,
            'minimum_purchase'   => $this->minimum_purchase,
            'per_referrer_limit' => $this->per_referrer_limit,
            'total_limit'        => $this->total_limit,
            'activated'          => $this->activated_at !== null,
            'created_at'         => $this->created_at?->toIso8601String(),
            'created_by'         => $this->creator?->name,
            'updated_at'         => $this->updated_at?->toIso8601String(),
            'updated_by'         => $this->updater?->name,
        ];
    }
}
