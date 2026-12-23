<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\Storefront;
use App\Models\User\Workspace;
use App\Repositories\User\EcommercePaymentMethodRepository;
use App\Services\Api\BusinessSetup\ExchangeRateService;
use App\Services\Shared\Features;
use App\Support\FeatureCatalog;

/**
 * The currencies a storefront sells in (Doc 19 section 19.4): its default
 * one - the business's base currency while that has no rate - and those of
 * its list it can be paid in on the day: each one of the business's still,
 * with an exchange rate and a payment method that takes it, so that no
 * customer chooses one they cannot check out in. While stores in several
 * currencies are held back (Admin > Feature Flags), its default one alone.
 *
 * Its customers choose among them (StoreVisitor): its prices, their cart and
 * its checkout are in the one chosen, and the order placed keeps it.
 */
class StorefrontCurrencies
{
    /** What a currency waits for, before a storefront sells in it: an exchange rate, or a payment method that takes it. */
    public const RATE = 'rate';

    public const PAYMENT = 'payment';

    public function __construct(
        protected ExchangeRateService $exchangeRates,
        protected EcommercePaymentMethodRepository $methods,
        protected Features $features,
    ) {}

    /**
     * What $storefront sells in on $date: each currency's rate - base units
     * for one of it - by its code, its default one first.
     *
     * @return non-empty-array<string, string>
     */
    public function of(Workspace $workspace, Storefront $storefront, string $date): array
    {
        $rate   = $storefront->currency ? $this->rateOn($workspace, $storefront->currency, $date) : null;
        $sold   = $rate !== null ? [$storefront->currency => $rate] : [$workspace->base_currency => '1'];
        $others = array_diff(array_intersect($storefront->currencies ?? [], $workspace->currencyCodes()), array_keys($sold));

        if ($others === [] || ! $this->features->isOn(FeatureCatalog::STORE_CURRENCIES, $workspace)) {
            return $sold;
        }

        foreach (array_intersect($others, $this->methods->currencies($workspace)) as $currency) {
            $rate = $this->rateOn($workspace, $currency, $date);
            $sold = $rate === null ? $sold : [...$sold, $currency => $rate];
        }

        return $sold;
    }

    /**
     * What each of the business's currencies waits for on $date before its
     * storefronts sell in it, by its code: none of those ready.
     *
     * @return array<string, string>
     */
    public function waiting(Workspace $workspace, string $date): array
    {
        $taken   = $this->methods->currencies($workspace);
        $waiting = [];

        foreach ($workspace->currencyCodes() as $currency) {
            if ($this->rateOn($workspace, $currency, $date) === null) {
                $waiting[$currency] = self::RATE;
            } elseif (! in_array($currency, $taken, true)) {
                $waiting[$currency] = self::PAYMENT;
            }
        }

        return $waiting;
    }

    /** $currency's rate on $date - '1' for the base currency; none without one above zero. */
    private function rateOn(Workspace $workspace, string $currency, string $date): ?string
    {
        $rate = $this->exchangeRates->rateOn($workspace, $currency, $date);

        return $rate !== null && bccomp((string) $rate, '0', 10) > 0 ? (string) $rate : null;
    }
}
