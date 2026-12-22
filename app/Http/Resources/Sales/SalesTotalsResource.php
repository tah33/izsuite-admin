<?php

namespace App\Http\Resources\Sales;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A sales document's totals as the form holds it now (see
 * SalesFormService::calculate()): each line's amounts in the form's order,
 * the totals, and the tax breakdown. Amounts go out as strings to the cent.
 */
class SalesTotalsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'lines'            => array_values($this->resource['lines']),
            'subtotal'         => $this->resource['subtotal'],
            'discount_total'   => $this->resource['discount_total'],
            'tax_total'        => $this->resource['tax_total'],
            'grand_total'      => $this->resource['grand_total'],
            'base_grand_total' => $this->resource['base_grand_total'],
            'taxes'            => $this->resource['taxes'],
            // An invoice's coupon (Doc 21 Phase G2a), when its form gives a code: taken - a part of discount_total - or why not.
            ...(array_key_exists('coupon', $this->resource) ? [
                'coupon'         => $this->resource['coupon'],
                'coupon_refused' => $this->resource['coupon_refused'],
                // Doc 21 Phase G3a: and the loyalty points it spends - a part of discount_total too - or why they cannot be.
                'points'         => $this->resource['points'],
                'points_refused' => $this->resource['points_refused'],
                // Doc 21 Phase G3b: the customer's points available to spend, and their name.
                'points_available' => $this->resource['points_available'],
            ] : []),
            // An invoice's referral code (Doc 21 Phase H3e), when its form asks: whether its field is offered, and whose it is and what it gives - or why it is not taken.
            ...(array_key_exists('referral_offered', $this->resource) ? [
                'referral_offered' => $this->resource['referral_offered'],
                'referral'         => $this->resource['referral'],
                'referral_refused' => $this->resource['referral_refused'],
            ] : []),
        ];
    }
}
