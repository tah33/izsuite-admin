<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Loyalty now and in a period (Doc 21 Phase I3a), as its Overview,
 * Marketing's and the Dashboard show it - LoyaltyOverviewService::figures():
 * the active members and who joined; the points issued, taken back, redeemed
 * and given back; the coupons running; the referrals that qualified.
 */
class LoyaltyFiguresResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'members'   => $this->resource['members'],
            'points'    => $this->resource['points'],
            'coupons'   => $this->resource['coupons'],
            'referrals' => $this->resource['referrals'],
        ];
    }
}
