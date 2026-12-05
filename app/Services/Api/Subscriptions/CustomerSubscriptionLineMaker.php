<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanLine;
use App\Support\Decimal;
use Illuminate\Validation\ValidationException;

/**
 * A subscription's line made from its plan version's (Doc 20 Phase B1): a
 * draft's lines and add-ons each time it is saved, and (Phase D2b) an add-on
 * an active subscription takes later - each at the quantity given where it
 * is priced by quantity, the plan's otherwise, metered usage none.
 */
class CustomerSubscriptionLineMaker
{
    /** Priced at the quantity a subscription takes of it. */
    public const BY_QUANTITY = [CustomerPlan::PER_UNIT, CustomerPlan::GRADUATED, CustomerPlan::VOLUME];

    /** Not in what each period bills by its price: billed by its usage, or once. */
    public const NOT_EACH_PERIOD = [CustomerPlan::METERED, CustomerPlan::ONE_TIME];

    public function __construct(protected CustomerPlanPricing $pricing) {}

    /**
     * One line kept from its plan version's $line (a version's snapshot
     * line), at the place $index of it; a missing quantity refused at $at.
     */
    public function make(array $line, int $index, mixed $quantity, string $at, bool $addon, int $position): array
    {
        $model   = $line['billing_model'];
        $metered = $model === CustomerPlan::METERED;

        if (in_array($model, self::BY_QUANTITY, true) && ($quantity === null || $quantity === '')) {
            throw ValidationException::withMessages([$at => 'Enter how many it takes.']);
        }

        $quantity = match (true) {
            $metered                                   => '0.000',
            in_array($model, self::BY_QUANTITY, true) => Decimal::round(Decimal::of((string) $quantity), 3),
            default                                    => (string) ($line['quantity'] ?? '1.000'),
        };
        $tiers = in_array($model, CustomerPlanLine::TIERED, true) ? ($line['tiers'] ?? []) : null;

        return [
            'is_addon'          => $addon,
            'plan_position'     => $index,
            'item_id'           => (int) $line['item_id'],
            'description'       => $line['description'] ?? null,
            'billing_model'     => $model,
            'charge_kind'       => $model === CustomerPlan::ONE_TIME ? ($line['charge_kind'] ?? 'other') : null,
            'usage_metric_id'   => $line['usage_metric_id'] ?? null,
            'quantity'          => $quantity,
            'included_quantity' => $metered ? (string) ($line['included_quantity'] ?? '0.000') : null,
            'unit_price'        => (string) ($line['unit_price'] ?? '0.00'),
            'tiers'             => $tiers,
            'discountable'      => (bool) ($line['discountable'] ?? true),
            'amount'            => $metered ? null : $this->pricing->amount($model, $quantity, (string) ($line['unit_price'] ?? '0'), $tiers ?? []),
            'position'          => $position,
        ];
    }

    /** $line at $quantity: what it then comes to each period, by its price or tiers. */
    public function amountAt(string $model, string $quantity, string $unitPrice, ?array $tiers): ?string
    {
        return $model === CustomerPlan::METERED ? null : $this->pricing->amount($model, $quantity, $unitPrice, $tiers ?? []);
    }

    /** What each period's recurring charges come to: metered usage and one-time add-ons aside. */
    public function recurring(array $lines): string
    {
        return Decimal::sum(array_map(
            fn (array $line) => in_array($line['billing_model'], self::NOT_EACH_PERIOD, true) ? '0' : (string) $line['amount'],
            $lines,
        ));
    }

    /** What a discount is taken from: the recurring charges that take one. */
    public function discountBase(array $lines): string
    {
        return Decimal::sum(array_map(
            fn (array $line) => $line['discountable'] && ! in_array($line['billing_model'], self::NOT_EACH_PERIOD, true) ? (string) $line['amount'] : '0',
            $lines,
        ));
    }
}
