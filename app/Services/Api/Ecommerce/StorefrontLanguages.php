<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\Storefront;
use App\Models\User\StorefrontCustomer;
use App\Services\Shared\Features;
use App\Support\FeatureCatalog;
use App\Support\StoreLanguage;
use Illuminate\Support\Arr;

/**
 * The languages a storefront speaks (Doc 19 section 19.4): its default one,
 * then the others it lists - those izSuite has words in (StoreLanguage),
 * English where it has none in the default one. Its visitor chooses among
 * them (StoreVisitor), and what they do there - a cart, an order, a new
 * contact - keeps the one they read it in, so their e-mails are in it. Its
 * default alone while izSuite holds the other languages back.
 */
class StorefrontLanguages
{
    public function __construct(
        protected StoreVisitor $visitor,
        protected Features $features,
    ) {}

    /** @return non-empty-list<string> */
    public function of(Storefront $storefront): array
    {
        $default = in_array($storefront->default_language, StoreLanguage::SPOKEN, true) ? $storefront->default_language : StoreLanguage::ENGLISH;
        $others  = array_diff(array_intersect($storefront->languages ?? [], StoreLanguage::SPOKEN), [$default]);

        return $others !== [] && $this->several($storefront) ? [$default, ...$others] : [$default];
    }

    /** The one $storefront's visitor reads it in: the one they chose, while it speaks it, else its default one. */
    public function current(Storefront $storefront): string
    {
        $spoken = $this->of($storefront);
        $chosen = $this->visitor->language();

        return in_array($chosen, $spoken, true) ? $chosen : $spoken[0];
    }

    /** The one a contact $storefront makes prefers: as they read it - or its default one, which izSuite may have no words in. */
    public function preferred(Storefront $storefront): string
    {
        $read = $this->current($storefront);

        return in_array($read, $storefront->languages ?? [], true) ? $read : $storefront->default_language;
    }

    /**
     * The language $storefront writes to a customer in: the first izSuite has
     * words in of the one they chose on their $account, $used - the one they
     * ordered or filled their cart in - and its default one.
     */
    public function toWriteIn(Storefront $storefront, ?StorefrontCustomer $account, ?string $used): string
    {
        $wanted = $this->several($storefront) ? [$account?->language, $used, $storefront->default_language] : [$storefront->default_language];

        return Arr::first($wanted, fn (?string $language) => in_array($language, StoreLanguage::SPOKEN, true)) ?? StoreLanguage::ENGLISH;
    }

    private function several(Storefront $storefront): bool
    {
        return $this->features->isOn(FeatureCatalog::STORE_LANGUAGES, $storefront->workspace);
    }
}
