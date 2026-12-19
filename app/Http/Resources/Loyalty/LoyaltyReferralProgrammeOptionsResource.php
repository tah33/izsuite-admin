<?php

namespace App\Http\Resources\Loyalty;

use App\Models\User\LoyaltyReferralProgramme;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Doc 21 Phase H3a: what a referral programme's form offers - its rewards, the coupons whose terms a code may take, the loyalty programmes giving points, and what qualifies a referral. */
class LoyaltyReferralProgrammeOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $options = $this->resource;

        return [
            'rewards'        => collect(LoyaltyReferralProgramme::REWARDS)->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values(),
            'qualifications' => collect(LoyaltyReferralProgramme::QUALIFICATIONS)->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values(),
            'coupons'        => $options['coupons']->map(fn ($coupon) => ['id' => $coupon->id, 'name' => $coupon->name, 'code' => $coupon->code, 'status' => $coupon->status])->values(),
            'programmes'     => $options['programmes']->map(fn ($programme) => ['id' => $programme->id, 'name' => $programme->name, 'points_name' => $programme->points_name, 'status' => $programme->status])->values(),
        ];
    }
}
