<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase G4a: a reward a member redeemed, as their page lists it - the
 * reward, the points it took, whether its code was issued, the benefit given
 * or it was cancelled; its code with its last day and whether it was used;
 * who redeemed it and when.
 */
class LoyaltyRewardRedemptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'reward'       => ['id' => $this->reward_id, 'name' => $this->reward?->name, 'kind' => $this->reward?->kind],
            'points'       => $this->points,
            'status'       => $this->status,
            'code'         => $this->coupon ? [
                'id'      => $this->coupon->id,
                'code'    => $this->coupon->code,
                'ends_on' => $this->coupon->ends_on?->toDateString(),
                'used'    => (int) ($this->coupon->uses ?? 0) > 0,
            ] : null,
            'by'           => $this->creator?->name,
            'created_at'   => $this->created_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
        ];
    }
}
