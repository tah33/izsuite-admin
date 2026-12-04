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
 *
 * Phase C1: those parts (portions()) are what an invoice bills - each a
 * quantity at a price, the way an invoice line comes to its amount - so a
 * tiered line's invoice lines add up, to the cent, to what it comes to here.
 */
class CustomerPlanPricing
{
    /** @param  list<array{up_to: ?string, unit_price: string, flat_fee?: string}>  $tiers */
    public function amount(string $model, string $quantity, string $unitPrice, array $tiers = [], ?string $included = null): string
    {
        if ($model === CustomerPlan::METERED) {
            return bccomp($quantity, '0', 3) <= 0 ? '0.00' : $this->times(Decimal::max('0', bcsub($quantity, $included ?? '0', 3)), $unitPrice);
        }

        return Decimal::sum(array_map(fn (array $part) => $this->times($part['quantity'], $part['unit_price']), $this->portions($model, $quantity, $unitPrice, $tiers)));
    }

    /**
     * The parts a line's amount is made of, each a quantity (to 3 places) at
     * a price (to 2): its quantity at its price; a graduated line's portion
     * in each tier it reaches, with each one's flat fee; a volume line's
     * quantity at its tier's price, with that tier's flat fee. Each says its
     * tier, from 0, and whether it is a flat fee. None for no quantity, or
     * for metered usage, which is billed by its usage (Phase F).
     *
     * @param  list<array{up_to: ?string, unit_price: string, flat_fee?: string}>  $tiers
     * @return list<array{quantity: string, unit_price: string, tier: ?int, flat_fee: bool}>
     */
    public function portions(string $model, string $quantity, string $unitPrice, array $tiers = []): array
    {
        if (bccomp($quantity, '0', 3) <= 0 || $model === CustomerPlan::METERED) {
            return [];
        }

        return match ($model) {
            CustomerPlan::GRADUATED => $this->graduated($quantity, array_values($tiers)),
            CustomerPlan::VOLUME    => $this->volume($quantity, array_values($tiers)),
            default                 => [$this->part($quantity, $unitPrice, null)],
        };
    }

    private function graduated(string $quantity, array $tiers): array
    {
        $parts = [];
        $from  = '0';

        foreach ($tiers as $index => $tier) {
            if (bccomp($quantity, $from, 3) <= 0) {
                break;
            }

            $to    = $tier['up_to'] === null ? $quantity : Decimal::min($quantity, $tier['up_to']);
            $parts = [...$parts, $this->part(bcsub($to, $from, 3), $tier['unit_price'], $index), ...$this->flatFee($tier, $index)];
            $from  = $tier['up_to'] ?? $quantity;
        }

        return $parts;
    }

    private function volume(string $quantity, array $tiers): array
    {
        foreach ($tiers as $index => $tier) {
            if ($tier['up_to'] === null || bccomp($quantity, $tier['up_to'], 3) <= 0) {
                return [$this->part($quantity, $tier['unit_price'], $index), ...$this->flatFee($tier, $index)];
            }
        }

        return [];
    }

    /** @return array{quantity: string, unit_price: string, tier: ?int, flat_fee: bool} */
    private function part(string $quantity, string $price, ?int $tier, bool $flatFee = false): array
    {
        return ['quantity' => bcadd($quantity, '0', 3), 'unit_price' => bcadd($price, '0', 2), 'tier' => $tier, 'flat_fee' => $flatFee];
    }

    /** A tier's flat fee as a part of its own - none when it has none. */
    private function flatFee(array $tier, int $index): array
    {
        $fee = (string) ($tier['flat_fee'] ?? '0');

        return bccomp($fee, '0', 2) > 0 ? [$this->part('1', $fee, $index, true)] : [];
    }

    private function times(string $quantity, string $price): string
    {
        return Decimal::round(bcmul($quantity, $price, 6), 2);
    }
}
