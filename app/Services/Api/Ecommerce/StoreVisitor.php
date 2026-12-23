<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\CatalogProduct;
use App\Models\User\StorefrontCustomer;

/**
 * Who a storefront's request is from (Doc 19 Phase E3): a visitor, or the
 * customer signed in by X-Customer-Token - set by the store.customer
 * middleware for the request alone. What the store shows and its prices
 * follow it:
 *
 * - its lists, search and facets show the listings for everyone, and those
 *   kept for signed-in customers to a customer signed in; a listing kept for
 *   its link opens at its link, as one for signed-in customers does for
 *   them (StorefrontCatalogRepository);
 * - (Doc 21 Phase K2) the listings and collections for chosen customer
 *   groups show to a customer whose contact is in one of them now, and are
 *   not there for anyone else (StorefrontTaxonomyRepository too);
 * - with full Sales, a customer's own price lists come before the store's
 *   (StorefrontPricing);
 * - (Doc 19 section 19.4) its prices are in the currency they chose, while
 *   the store sells in it, and its words in the language they read it in,
 *   while it speaks it: both set by the store.choices middleware.
 */
class StoreVisitor
{
    private ?StorefrontCustomer $customer = null;

    private ?string $currency = null;

    private ?string $language = null;

    public function signIn(?StorefrontCustomer $customer): void
    {
        $this->customer = $customer;
    }

    public function customer(): ?StorefrontCustomer
    {
        return $this->customer;
    }

    /** $currency as they chose it, whether the store sells in it or not - none for its default one. */
    public function chooseCurrency(?string $currency): void
    {
        $this->currency = $currency;
    }

    public function currency(): ?string
    {
        return $this->currency;
    }

    /** $language as they read the store in, whether it speaks it or not (StorefrontLanguages) - none for its default one. */
    public function chooseLanguage(?string $language): void
    {
        $this->language = $language;
    }

    public function language(): ?string
    {
        return $this->language;
    }

    /** Doc 21 Phase K2: the contact whose customer groups count - none for a visitor, nor for an account not verified yet. */
    public function contactId(): ?int
    {
        return $this->customer?->contact_id;
    }

    /** The listings' visibilities shown in the store's lists - of those for chosen customer groups, their own groups' alone. */
    public function listed(): array
    {
        return $this->customer
            ? [CatalogProduct::VISIBLE_PUBLIC, CatalogProduct::VISIBLE_CUSTOMERS, CatalogProduct::VISIBLE_GROUPS]
            : [CatalogProduct::VISIBLE_PUBLIC];
    }

    /** The visibilities a listing opens at its link with: those listed, and those kept for their link. */
    public function reachable(): array
    {
        return [...$this->listed(), CatalogProduct::VISIBLE_LINK];
    }
}
