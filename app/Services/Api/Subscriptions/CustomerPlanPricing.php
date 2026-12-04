<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Support\Decimal;

/**
 * What a plan line comes to for a quantity (Doc 20 section 20.7 - Phase A2),
 * worked out exactly, each part to the cent:
 *
 * - Fixed Price, Per-Unit Quantity or One-time: its quantity at its price;
 * - Graduated: each portion of the quantity at its own tier's price, with the
 *   flat fee of each tier it reaches;
 * - Volume: every unit at the price of the tier the whole quantity falls in,
 *   with that tier's flat fee;
 * - Metered Usage: the usage over what it includes, at its price.
 *
 * No quantity comes to nothing. A tier is ['up_to' => ?string, 'unit_price'
 * => string, 'flat_fee' => string], in order, the last up to none.
 */
class CustomerPlanPricing
{
    /** @param  list<array{up_to: ?string, unit_price: string, flat_fee?: string}>  $tiers */
    public function amount(string $model, string $quantity, string $unitPrice, array $tiers = [], ?string $included = null): string
    {
        if (bccomp($quantity, '0', 3) <= 0) {
            return '0.00';
        }

        return match ($model) {
            CustomerPlan::GRADUATED => $this->graduated($quantity, $tiers),
            CustomerPlan::VOLUME    => $this->volume($quantity, $tiers),
            CustomerPlan::METERED   => $this->times(Decimal::max('0', bcsub($quantity, $included ?? '0', 3)), $unitPrice),
            default                 => $this->times($quantity, $unitPrice),
        };
    }

    private function graduated(string $quantity, array $tiers): string
    {
        $parts = [];
        $from  = '0';

        foreach ($tiers as $tier) {
            if (bccomp($quantity, $from, 3) <= 0) {
                break;
            }

            $to      = $tier['up_to'] === null ? $quantity : Decimal::min($quantity, $tier['up_to']);
            $parts[] = bcadd($this->times(bcsub($to, $from, 3), $tier['unit_price']), $tier['flat_fee'] ?? '0', 2);
            $from    = $tier['up_to'] ?? $quantity;
        }

        return Decimal::sum($parts);
    }

    private function volume(string $quantity, array $tiers): string
    {
        foreach ($tiers as $tier) {
            if ($tier['up_to'] === null || bccomp($quantity, $tier['up_to'], 3) <= 0) {
                return bcadd($this->times($quantity, $tier['unit_price']), $tier['flat_fee'] ?? '0', 2);
            }
        }

        return '0.00';
    }

    private function times(string $quantity, string $price): string
    {
        return Decimal::round(bcmul($quantity, $price, 6), 2);
    }
}
