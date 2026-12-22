<?php

namespace App\Http\Resources\Ecommerce;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase H3a: a signed-in customer's referral page - the programme
 * taking referrals, if one is, with what it gives them and the friends they
 * refer; their code and link, blocked or not; how many friends they referred
 * and how many were rewarded; whether they may make their code now; and the
 * codes referrals gave them (Phase H3c).
 */
class StoreReferralResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $page = $this->resource;

        return [
            'programme' => $page['programme'],
            'code'      => $page['code'],
            'link'      => $page['link'],
            'blocked'   => $page['blocked'],
            'referred'  => $page['referred'],
            'rewarded'  => $page['rewarded'],
            'can_make'  => $page['can_make'],
            'rewards'   => $page['rewards'],
        ];
    }
}
