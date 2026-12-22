<?php

namespace App\Http\Resources\Loyalty;

use App\Models\User\LoyaltyReferralProgramme;
use Illuminate\Http\Request;

/**
 * Doc 21 Phase H3c: a referral's record - as the list shows it, with its
 * referrer's code, when it was paid in full, qualified and rewarded; why it
 * was held for review, and who reviewed it; and each side's reward: what it
 * is to be given while it is not settled, and what stands in its way; then
 * the code or the points it was given, or why it was given none.
 */
class LoyaltyReferralDetailsResource extends LoyaltyReferralResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'referrer_id'  => $this->referral_code_id,
            'waiting_days' => $this->programme?->waiting_days,
            'paid_on'      => $this->paid_on?->toDateString(),
            'qualified_at' => $this->qualified_at?->toIso8601String(),
            'rewarded_at'  => $this->rewarded_at?->toIso8601String(),
            'review'       => $this->review ?? [],
            'reviewed_by'  => $this->reviewer?->name,
            'reviewed_at'  => $this->reviewed_at?->toIso8601String(),
            'sides'        => array_combine(LoyaltyReferralProgramme::SIDES, array_map($this->side(...), LoyaltyReferralProgramme::SIDES)),
        ];
    }

    private function side(string $side): array
    {
        $coupon = $this->{"{$side}Coupon"};
        $entry  = $this->{"{$side}Entry"};

        return [
            'promised' => $this->sides[$side]['promised'] ?? null,
            'obstacle' => $this->sides[$side]['obstacle'] ?? null,
            'code'     => $coupon ? ['id' => $coupon->id, 'code' => $coupon->code, 'ends_on' => $coupon->ends_on?->toDateString(), 'used' => (bool) $coupon->used] : null,
            'points'   => $entry ? [
                'points'  => $entry->points,
                'name'    => $entry->membership->programme->points_name,
                'member'  => ['id' => $entry->membership->id, 'number' => $entry->membership->number],
            ] : null,
            'note'     => $this->{"{$side}_note"},
        ];
    }
}
