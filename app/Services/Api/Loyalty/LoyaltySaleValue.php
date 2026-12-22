<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\Item;
use App\Models\User\LoyaltyEarningRule;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\LoyaltyProgrammeExclusion;
use App\Models\User\SalesDocument;
use App\Services\Api\Pos\PosPricing;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * Doc 21 Phase F2c (21.22): what a sale - an invoice, or a credit note of
 * one - counts for in a loyalty programme. Its lines count but those it
 * leaves out: an item, a category or a brand it excludes, a deposit taken
 * off, the POS's cash rounding, and an online order's shipping when it
 * excludes shipping. Their value is the price after the discounts - or
 * before them, unless it excludes discounts - with the tax, unless it
 * excludes tax. Their points: those for the value, in the base currency -
 * so many per so much spent, rounded down - and its item, category and
 * brand rules' points for each whole unit, its quantity rule's once.
 * Decimal throughout, never floating point.
 */
class LoyaltySaleValue
{
    private const SCALE = 10;

    /**
     * $document's $lines (LoyaltySaleRepository::linesOf's) in $programme
     * (loaded withEarning), made by an app of $family: their value, in the
     * document's currency, and spent, in the base currency - a tier's spending
     * (Phase F3a); the whole units of the items among them; and the points
     * they earn.
     *
     * @return array{value: string, spent: string, units: int, points: int}
     */
    public function of(LoyaltyProgramme $programme, SalesDocument $document, Collection $lines, string $family): array
    {
        // The document's discount is shared over its lines by amount, as SalesCalculator shares it - a deposit taken off not among them.
        $shared = Decimal::sum($lines->whereNull('deposit_invoice_id')->pluck('amount')->map(fn ($amount) => Decimal::of($amount)), self::SCALE);
        $value  = '0';
        $units  = 0;
        $points = 0;

        foreach ($lines as $line) {
            if (! $this->counts($programme, $line, $family)) {
                continue;
            }

            $value = bcadd($value, $this->valueOf($programme, $document, $line, $shared), self::SCALE);

            if ($line->item_id !== null) {
                $whole   = max(0, (int) bcdiv(Decimal::of($line->quantity), '1', 0));
                $units  += $whole;
                $points += $whole * $this->perUnit($programme, $line);
            }
        }

        $quantity = $programme->ruleOf(LoyaltyEarningRule::QUANTITY);

        if ($quantity && $units >= (int) $quantity->min_quantity) {
            $points += (int) $quantity->points;
        }

        $spent = Decimal::round(bcmul($value, Decimal::of((string) $document->exchange_rate), self::SCALE));

        return ['value' => $value, 'spent' => $spent, 'units' => $units, 'points' => $points + $this->forSpending($programme, $spent)];
    }

    /**
     * Phase H3c: what $document's items come to, in its currency, whatever a
     * programme counts: after their discounts, before tax, delivery left out.
     */
    public function net(SalesDocument $document, Collection $lines, string $family): string
    {
        $plain = new LoyaltyProgramme(['exclude_tax' => true, 'exclude_discounts' => true, 'exclude_shipping' => true, 'exclude_gift_cards' => false]);
        $plain->setRelation('rules', collect())->setRelation('exclusions', collect());

        return $this->of($plain, $document, $lines, $family)['value'];
    }

    /** Whether $line counts: not a deposit taken off, nor the POS's cash rounding, nor shipping left out, nor a gift card sold left out, nor an item left out. */
    private function counts(LoyaltyProgramme $programme, object $line, string $family): bool
    {
        if ($line->deposit_invoice_id !== null) {
            return false;
        }

        if ($line->item_id === null) {
            return match ($family) {
                'pos'       => $line->name !== PosPricing::ROUNDING,
                // An online order's line with no item is its shipping.
                'ecommerce' => ! $programme->exclude_shipping,
                default     => true,
            };
        }

        // Doc 21 Phase H2g: a gift card sold earns nothing while the programme leaves them out - what it later pays for does.
        if ($programme->exclude_gift_cards && ($line->item_type ?? null) === Item::TYPE_GIFT_CARD) {
            return false;
        }

        return ! $programme->exclusions->contains(fn (LoyaltyProgrammeExclusion $out) => ($out->item_id !== null && $out->item_id === (int) $line->item_id)
            || ($out->item_category_id !== null && $out->item_category_id === $this->id($line->category_id))
            || ($out->item_brand_id !== null && $out->item_brand_id === $this->id($line->brand_id)));
    }

    /** $line's value: its amount after its share of the document's discount - or its price before both - with or without its tax. */
    private function valueOf(LoyaltyProgramme $programme, SalesDocument $document, object $line, string $shared): string
    {
        $amount = Decimal::of($line->amount);
        $kept   = Decimal::isZero($shared) ? '0' : bcdiv(bcmul($amount, bcsub($shared, Decimal::of($document->discount_total), self::SCALE), self::SCALE), $shared, self::SCALE);
        $tax    = Decimal::of($line->tax_amount);
        $net    = $document->price_tax_mode === 'inclusive' ? bcsub($kept, $tax, self::SCALE) : $kept;

        // Points on the price before discounts: its net and tax as they would be undiscounted.
        if (! $programme->exclude_discounts && bccomp($kept, '0', self::SCALE) > 0) {
            $factor = bcdiv(bcmul(Decimal::of($line->quantity), Decimal::of($line->unit_price), self::SCALE), $kept, self::SCALE);
            $net    = bcmul($net, $factor, self::SCALE);
            $tax    = bcmul($tax, $factor, self::SCALE);
        }

        return $programme->exclude_tax ? $net : bcadd($net, $tax, self::SCALE);
    }

    /** The points of $programme's item, category and brand rules for one unit of $line's item - every rule it meets. */
    private function perUnit(LoyaltyProgramme $programme, object $line): int
    {
        return (int) $programme->rules->filter(fn (LoyaltyEarningRule $rule) => match ($rule->kind) {
            LoyaltyEarningRule::ITEM     => $rule->item_id === (int) $line->item_id,
            LoyaltyEarningRule::CATEGORY => $rule->item_category_id !== null && $rule->item_category_id === $this->id($line->category_id),
            LoyaltyEarningRule::BRAND    => $rule->item_brand_id !== null && $rule->item_brand_id === $this->id($line->brand_id),
            default                      => false,
        })->sum('points');
    }

    /** The points for $spent, in $programme's base currency: so many for each whole amount, rounded down. */
    private function forSpending(LoyaltyProgramme $programme, string $spent): int
    {
        $per = Decimal::of($programme->earn_per);

        if (! $programme->earn_points || bccomp($per, '0', 2) <= 0 || bccomp($spent, '0', 2) <= 0) {
            return 0;
        }

        return (int) bcdiv($spent, $per, 0) * $programme->earn_points;
    }

    private function id(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
