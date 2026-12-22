<?php

namespace App\Http\Resources\Ecommerce;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A storefront customer's account on its own page (Doc 19 Phase E3): what
 * StoreCustomerResource gives, with its language, whether it takes
 * marketing by e-mail - null until its e-mail is verified - and the store's
 * languages to choose from.
 */
class StoreAccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            ...(new StoreCustomerResource($this->resource['customer']))->resolve($request),
            'language'          => $this->resource['customer']->language,
            'marketing'         => $this->resource['marketing'],
            // Doc 21 Phase A2c: agreed to, and waiting for them to confirm it by e-mail.
            'marketing_pending' => $this->resource['marketing_pending'] ?? false,
            'languages'         => $this->resource['languages'],
            // Doc 21 Phase H3b: whether the account leads to its referral page.
            'referrals'         => $this->resource['referrals'] ?? false,
        ];
    }
}
